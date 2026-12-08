package main

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/sha1"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"flag"
	"fmt"
	"hash/crc32"
	"io"
	"math"
	"net"
	"os"
	"sort"
	"sync"
	"sync/atomic"
	"time"

	"github.com/klauspost/reedsolomon"
	kcp "github.com/xtaci/kcp-go/v5"
	"golang.org/x/crypto/pbkdf2"
)

type GoldenVectors struct {
	KcpSegments []KcpSegmentVector `json:"kcp_segments"`
	Crypto      []CryptoVector     `json:"crypto"`
	Fec         []FecVector        `json:"fec"`
	Oob         OobVector          `json:"oob"`
}

type KcpSegmentVector struct {
	Name string `json:"name"`
	Conv uint32 `json:"conv"`
	Cmd  uint8  `json:"cmd"`
	Frg  uint8  `json:"frg"`
	Wnd  uint16 `json:"wnd"`
	Ts   uint32 `json:"ts"`
	Sn   uint32 `json:"sn"`
	Una  uint32 `json:"una"`
	Data string `json:"data_hex"`
	Wire string `json:"wire_hex"`
}

type CryptoVector struct {
	Mode      string `json:"mode"`
	KeyHex    string `json:"key_hex"`
	NonceHex  string `json:"nonce_hex"`
	PlainHex  string `json:"plain_hex"`
	WireHex   string `json:"wire_hex"`
}

type FecVector struct {
	DataShards   int      `json:"data_shards"`
	ParityShards int      `json:"parity_shards"`
	PayloadsHex  []string `json:"payloads_hex"`
	DataPktsHex  []string `json:"data_pkts_hex"`
	ParityPktsHex []string `json:"parity_pkts_hex"`
}

type OobVector struct {
	Conv       uint32 `json:"conv"`
	PayloadHex string `json:"payload_hex"`
	PacketHex  string `json:"packet_hex"`
}

func dumpGolden(outPath string) error {
	gv := GoldenVectors{}

	// 1. KCP segment header vectors
	makeSeg := func(name string, conv uint32, cmd, frg uint8, wnd uint16, ts, sn, una uint32, data []byte) KcpSegmentVector {
		buf := make([]byte, 24+len(data))
		binary.LittleEndian.PutUint32(buf[0:], conv)
		buf[4] = cmd
		buf[5] = frg
		binary.LittleEndian.PutUint16(buf[6:], wnd)
		binary.LittleEndian.PutUint32(buf[8:], ts)
		binary.LittleEndian.PutUint32(buf[12:], sn)
		binary.LittleEndian.PutUint32(buf[16:], una)
		binary.LittleEndian.PutUint32(buf[20:], uint32(len(data)))
		copy(buf[24:], data)
		return KcpSegmentVector{
			Name: name, Conv: conv, Cmd: cmd, Frg: frg, Wnd: wnd, Ts: ts, Sn: sn, Una: una,
			Data: hex.EncodeToString(data),
			Wire: hex.EncodeToString(buf),
		}
	}
	gv.KcpSegments = append(gv.KcpSegments,
		makeSeg("push_hello", 0x11223344, kcp.IKCP_CMD_PUSH, 0, 128, 0x01020304, 7, 5, []byte("hello workerman kcp")),
		makeSeg("ack", 0x11223344, kcp.IKCP_CMD_ACK, 0, 64, 0x00001234, 9, 10, nil),
		makeSeg("wask", 0xdeadbeef, kcp.IKCP_CMD_WASK, 0, 0, 100, 0, 1, nil),
		makeSeg("wins", 0xdeadbeef, kcp.IKCP_CMD_WINS, 0, 32, 200, 0, 1, nil),
	)

	// 2. Crypto vectors (deterministic nonces)
	plain := []byte("0123456789abcdef-kcp-go-golden-payload-with-tail-bytes-!")
	nonce12 := []byte{0x01, 0x02, 0x03, 0x04, 0x05, 0x06, 0x07, 0x08, 0x09, 0x0a, 0x0b, 0x0c}
	nonce16 := []byte{0x10, 0x11, 0x12, 0x13, 0x14, 0x15, 0x16, 0x17, 0x18, 0x19, 0x1a, 0x1b, 0x1c, 0x1d, 0x1e, 0x1f}

	key16 := pbkdf2.Key([]byte("golden-pass"), []byte("golden-salt"), 1024, 16, sha1.New)
	key24 := pbkdf2.Key([]byte("golden-pass"), []byte("golden-salt"), 1024, 24, sha1.New)
	key32 := pbkdf2.Key([]byte("golden-pass"), []byte("golden-salt"), 1024, 32, sha1.New)

	// AES-GCM 128/192/256
	for _, tc := range []struct {
		mode string
		key  []byte
	}{
		{"aes-128-gcm", key16},
		{"aes-192-gcm", key24},
		{"aes-256-gcm", key32},
	} {
		blk, err := aes.NewCipher(tc.key)
		if err != nil {
			return err
		}
		gcm, err := cipher.NewGCM(blk)
		if err != nil {
			return err
		}
		wire := make([]byte, len(nonce12), len(nonce12)+len(plain)+gcm.Overhead())
		copy(wire, nonce12)
		wire = gcm.Seal(wire, nonce12, plain, nil)
		gv.Crypto = append(gv.Crypto, CryptoVector{
			Mode:     tc.mode,
			KeyHex:   hex.EncodeToString(tc.key),
			NonceHex: hex.EncodeToString(nonce12),
			PlainHex: hex.EncodeToString(plain),
			WireHex:  hex.EncodeToString(wire),
		})
	}

	// AES-CFB 128/192/256 + CRC32 (exact kcp-go BlockCrypt format)
	for _, tc := range []struct {
		mode string
		key  []byte
	}{
		{"aes-128-cfb", key16},
		{"aes-192-cfb", key24},
		{"aes-256-cfb", key32},
	} {
		bc, err := kcp.NewAESBlockCrypt(tc.key)
		if err != nil {
			return err
		}
		wire := make([]byte, 16+4+len(plain))
		copy(wire[:16], nonce16)
		copy(wire[20:], plain)
		csum := crc32.ChecksumIEEE(wire[20:])
		binary.LittleEndian.PutUint32(wire[16:20], csum)
		bc.Encrypt(wire, wire)
		gv.Crypto = append(gv.Crypto, CryptoVector{
			Mode:     tc.mode,
			KeyHex:   hex.EncodeToString(tc.key),
			NonceHex: hex.EncodeToString(nonce16),
			PlainHex: hex.EncodeToString(plain),
			WireHex:  hex.EncodeToString(wire),
		})
	}

	// SimpleXOR + CRC32
	{
		xorKey := []byte("simple-xor-secret")
		bc, err := kcp.NewSimpleXORBlockCrypt(xorKey)
		if err != nil {
			return err
		}
		wire := make([]byte, 16+4+len(plain))
		copy(wire[:16], nonce16)
		copy(wire[20:], plain)
		csum := crc32.ChecksumIEEE(wire[20:])
		binary.LittleEndian.PutUint32(wire[16:20], csum)
		bc.Encrypt(wire, wire)
		gv.Crypto = append(gv.Crypto, CryptoVector{
			Mode:     "xor",
			KeyHex:   hex.EncodeToString(xorKey),
			NonceHex: hex.EncodeToString(nonce16),
			PlainHex: hex.EncodeToString(plain),
			WireHex:  hex.EncodeToString(wire),
		})
	}

	// 3. FEC Reed-Solomon vectors matching kcp-go fecEncoder exact layout
	for _, cfg := range []struct {
		ds, ps int
	}{
		{4, 2},
		{10, 3},
		{3, 1},
	} {
		enc, err := reedsolomon.New(cfg.ds, cfg.ps)
		if err != nil {
			return err
		}
		payloads := make([][]byte, cfg.ds)
		dataPkts := make([][]byte, cfg.ds)
		maxLen := 0
		for i := 0; i < cfg.ds; i++ {
			// variable-length payloads to test zero-padding + size field
			p := make([]byte, 24+i*7)
			for j := range p {
				p[j] = byte((i*31 + j*17 + 5) & 0xff)
			}
			payloads[i] = p
			// FEC packet: seqid(4) + typeData(2) + size(2) + payload
			pkt := make([]byte, 6+2+len(p))
			binary.LittleEndian.PutUint32(pkt[0:4], uint32(i))
			binary.LittleEndian.PutUint16(pkt[4:6], 0xf1)
			binary.LittleEndian.PutUint16(pkt[6:8], uint16(2+len(p)))
			copy(pkt[8:], p)
			dataPkts[i] = pkt
			if len(pkt)-6 > maxLen {
				maxLen = len(pkt) - 6
			}
		}
		shards := make([][]byte, cfg.ds+cfg.ps)
		for i := 0; i < cfg.ds; i++ {
			shards[i] = make([]byte, maxLen)
			copy(shards[i], dataPkts[i][6:])
		}
		for i := 0; i < cfg.ps; i++ {
			shards[cfg.ds+i] = make([]byte, maxLen)
		}
		if err := enc.Encode(shards); err != nil {
			return err
		}
		fv := FecVector{
			DataShards:   cfg.ds,
			ParityShards: cfg.ps,
		}
		for i := 0; i < cfg.ds; i++ {
			fv.PayloadsHex = append(fv.PayloadsHex, hex.EncodeToString(payloads[i]))
			fv.DataPktsHex = append(fv.DataPktsHex, hex.EncodeToString(dataPkts[i]))
		}
		for i := 0; i < cfg.ps; i++ {
			pkt := make([]byte, 6+maxLen)
			binary.LittleEndian.PutUint32(pkt[0:4], uint32(cfg.ds+i))
			binary.LittleEndian.PutUint16(pkt[4:6], 0xf2)
			copy(pkt[6:], shards[cfg.ds+i])
			fv.ParityPktsHex = append(fv.ParityPktsHex, hex.EncodeToString(pkt))
		}
		gv.Fec = append(gv.Fec, fv)
	}

	// 4. OOB packet vector: seqid=0xffffffff(4) + typeOOB=0x00f3(2) + size(2) + conv(4) + payload
	{
		conv := uint32(0x11223344)
		oobPayload := []byte("oob-ping-payload")
		pkt := make([]byte, 6+2+4+len(oobPayload))
		binary.LittleEndian.PutUint32(pkt[0:4], 0xffffffff)
		binary.LittleEndian.PutUint16(pkt[4:6], 0xf3)
		binary.LittleEndian.PutUint16(pkt[6:8], uint16(2+4+len(oobPayload)))
		binary.LittleEndian.PutUint32(pkt[8:12], conv)
		copy(pkt[12:], oobPayload)
		gv.Oob = OobVector{
			Conv:       conv,
			PayloadHex: hex.EncodeToString(oobPayload),
			PacketHex:  hex.EncodeToString(pkt),
		}
	}

	b, err := json.MarshalIndent(gv, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(outPath, b, 0644)
}

func makeBlock(mode, keyHex string) (kcp.BlockCrypt, error) {
	if mode == "" || mode == "none" {
		return nil, nil
	}
	key, err := hex.DecodeString(keyHex)
	if err != nil {
		return nil, err
	}
	switch mode {
	case "aes-gcm":
		return kcp.NewAESGCMCrypt(key)
	case "aes-cfb":
		return kcp.NewAESBlockCrypt(key)
	case "xor":
		return kcp.NewSimpleXORBlockCrypt(key)
	default:
		return nil, fmt.Errorf("unknown crypto mode: %s", mode)
	}
}

func runServer(addr, cryptoMode, keyHex string, ds, ps int, framed bool, echoOob bool) error {
	block, err := makeBlock(cryptoMode, keyHex)
	if err != nil {
		return err
	}
	l, err := kcp.ListenWithOptions(addr, block, ds, ps)
	if err != nil {
		return err
	}
	defer l.Close()

	// Print bound address so test runner knows ephemeral port
	fmt.Printf("READY %s\n", l.Addr().String())
	os.Stdout.Sync()

	for {
		sess, err := l.AcceptKCP()
		if err != nil {
			return err
		}
		sess.SetStreamMode(true)
		sess.SetNoDelay(1, 10, 2, 1)
		sess.SetWindowSize(128, 128)
		sess.SetACKNoDelay(true)

		if echoOob && ds > 0 && ps > 0 {
			_ = sess.SetOOBHandler(func(b []byte) {
				resp := append([]byte("oob-echo:"), b...)
				_ = sess.SendOOB(resp)
			})
		}

		go func(s *kcp.UDPSession) {
			defer s.Close()
			if framed {
				var hdr [4]byte
				for {
					if _, err := io.ReadFull(s, hdr[:]); err != nil {
						return
					}
					total := binary.BigEndian.Uint32(hdr[:])
					if total < 4 || total > 4*1024*1024 {
						return
					}
					body := make([]byte, total-4)
					if _, err := io.ReadFull(s, body); err != nil {
						return
					}
					out := make([]byte, total)
					binary.BigEndian.PutUint32(out[:4], total)
					copy(out[4:], body)
					if _, err := s.Write(out); err != nil {
						return
					}
				}
			} else {
				buf := make([]byte, 65536)
				for {
					n, err := s.Read(buf)
					if err != nil {
						return
					}
					if _, err := s.Write(buf[:n]); err != nil {
						return
					}
				}
			}
		}(sess)
	}
}

func runClient(addr, cryptoMode, keyHex string, ds, ps int, framed bool, payloadSize, count int, sendOob string) error {
	block, err := makeBlock(cryptoMode, keyHex)
	if err != nil {
		return err
	}
	sess, err := kcp.DialWithOptions(addr, block, ds, ps)
	if err != nil {
		return err
	}
	defer sess.Close()
	sess.SetStreamMode(true)
	sess.SetNoDelay(1, 10, 2, 1)
	sess.SetWindowSize(128, 128)
	sess.SetACKNoDelay(true)
	_ = sess.SetDeadline(time.Now().Add(15 * time.Second))

	var oobCh chan []byte
	var oobOnce sync.Once
	if sendOob != "" && ds > 0 && ps > 0 {
		oobCh = make(chan []byte, 1)
		if err := sess.SetOOBHandler(func(b []byte) {
			cp := make([]byte, len(b))
			copy(cp, b)
			oobOnce.Do(func() { oobCh <- cp })
		}); err != nil {
			return err
		}
	}

	for i := 0; i < count; i++ {
		body := make([]byte, payloadSize)
		for j := range body {
			body[j] = byte((i*13 + j*7 + 3) & 0xff)
		}
		var wire []byte
		if framed {
			wire = make([]byte, 4+len(body))
			binary.BigEndian.PutUint32(wire[:4], uint32(len(wire)))
			copy(wire[4:], body)
		} else {
			wire = body
		}
		if _, err := sess.Write(wire); err != nil {
			return fmt.Errorf("write %d: %w", i, err)
		}
		got := make([]byte, len(wire))
		if _, err := io.ReadFull(sess, got); err != nil {
			return fmt.Errorf("read %d: %w", i, err)
		}
		if string(got) != string(wire) {
			return fmt.Errorf("mismatch on msg %d", i)
		}
	}

	if sendOob != "" && ds > 0 && ps > 0 {
		// Retry OOB a few times since it's unreliable UDP
		deadline := time.Now().Add(3 * time.Second)
		gotOob := false
		for time.Now().Before(deadline) {
			if err := sess.SendOOB([]byte(sendOob)); err != nil {
				return err
			}
			select {
			case resp := <-oobCh:
				expected := "oob-echo:" + sendOob
				if string(resp) != expected {
					return fmt.Errorf("oob mismatch: got %q want %q", string(resp), expected)
				}
				gotOob = true
			case <-time.After(150 * time.Millisecond):
			}
			if gotOob {
				break
			}
		}
		if !gotOob {
			return fmt.Errorf("timeout waiting for oob echo")
		}
	}

	// Give server a tiny moment to receive final ACK
	time.Sleep(50 * time.Millisecond)
	fmt.Printf("OK count=%d size=%d oob=%v conv=%d local=%s\n", count, payloadSize, sendOob != "", sess.GetConv(), sess.LocalAddr().(*net.UDPAddr).String())
	return nil
}

func runBench(addr, cryptoMode, keyHex, pass, salt string, keyLen, ds, ps int, framed bool, clients, size, durationSec int, benchMode string, rateHz int) error {
	if keyHex == "" && cryptoMode != "" && cryptoMode != "none" {
		if cryptoMode == "xor" {
			keyHex = hex.EncodeToString([]byte(pass))
		} else {
			key := pbkdf2.Key([]byte(pass), []byte(salt), 1024, keyLen, sha1.New)
			keyHex = hex.EncodeToString(key)
		}
	}
	if size < 20 {
		size = 20
	}

	var totalSent, totalRecv, totalErr, totalSeqErr, totalPayloadErr atomic.Int64
	var mu sync.Mutex
	var allRtts []float64
	workerPids := make(map[uint32]int64)

	stopCh := make(chan struct{})
	var wg sync.WaitGroup
	start := time.Now()

	for i := 0; i < clients; i++ {
		wg.Add(1)
		go func(cid int) {
			defer wg.Done()
			block, err := makeBlock(cryptoMode, keyHex)
			if err != nil {
				totalErr.Add(1)
				return
			}
			sess, err := kcp.DialWithOptions(addr, block, ds, ps)
			if err != nil {
				totalErr.Add(1)
				return
			}
			defer sess.Close()
			sess.SetStreamMode(true)
			sess.SetNoDelay(1, 20, 2, 1)
			sess.SetWindowSize(256, 256)
			sess.SetACKNoDelay(true)

			wireLen := size
			if framed {
				wireLen = 4 + size
			}
			sendBuf := make([]byte, wireLen)
			recvBuf := make([]byte, wireLen)
			bodyOff := 0
			if framed {
				binary.BigEndian.PutUint32(sendBuf[:4], uint32(wireLen))
				bodyOff = 4
			}
			copy(sendBuf[bodyOff:bodyOff+4], "KCPB")
			for j := bodyOff + 20; j < wireLen; j++ {
				sendBuf[j] = 'A'
			}

			localRtts := make([]float64, 0, 2048)
			localPids := make(map[uint32]int64)
			var seq uint32
			var ticker *time.Ticker

			if benchMode == "async-rate" && rateHz > 0 {
				var rwg sync.WaitGroup
				rwg.Add(1)
				go func() {
					defer rwg.Done()
					var expectedSeq uint32 = 1
					for {
						if _, err := io.ReadFull(sess, recvBuf); err != nil {
							select {
							case <-stopCh:
								return
							default:
							}
							fmt.Printf("[kcp-go cid=%d read err] %v\n", cid, err)
							totalErr.Add(1)
							return
						}
						rseq := binary.BigEndian.Uint32(recvBuf[bodyOff+4 : bodyOff+8])
						if rseq != expectedSeq {
							totalSeqErr.Add(1)
						}
						expectedSeq = rseq + 1
						if string(recvBuf[bodyOff:bodyOff+4]) != "KCPB" {
							totalPayloadErr.Add(1)
						} else if size > 20 {
							tag := byte((rseq ^ uint32(cid) ^ 0x5a) & 0xff)
							if recvBuf[bodyOff+20] != tag || recvBuf[wireLen-1] != tag {
								totalPayloadErr.Add(1)
							}
						}
						sentMs := math.Float64frombits(binary.BigEndian.Uint64(recvBuf[bodyOff+8 : bodyOff+16]))
						nowMs := float64(time.Now().UnixNano()) / 1e6
						rttMs := nowMs - sentMs
						if rttMs < 0 {
							rttMs = 0
						}
						totalRecv.Add(1)
						if len(localRtts) < 50000 {
							localRtts = append(localRtts, rttMs)
						}
						pid := binary.BigEndian.Uint32(recvBuf[bodyOff+16 : bodyOff+20])
						if pid > 0 {
							localPids[pid]++
						}
					}
				}()

				asyncTicker := time.NewTicker(time.Second / time.Duration(rateHz))
				defer asyncTicker.Stop()
				for {
					select {
					case <-stopCh:
						_ = sess.SetReadDeadline(time.Now())
						rwg.Wait()
						goto done
					case <-asyncTicker.C:
						seq++
						nowMs := float64(time.Now().UnixNano()) / 1e6
						binary.BigEndian.PutUint32(sendBuf[bodyOff+4:bodyOff+8], seq)
						binary.BigEndian.PutUint64(sendBuf[bodyOff+8:bodyOff+16], math.Float64bits(nowMs))
						binary.BigEndian.PutUint32(sendBuf[bodyOff+16:bodyOff+20], 0)
						if size > 20 {
							tag := byte((seq ^ uint32(cid) ^ 0x5a) & 0xff)
							sendBuf[bodyOff+20] = tag
							sendBuf[wireLen-1] = tag
						}
						if _, err := sess.Write(sendBuf); err != nil {
							fmt.Printf("[kcp-go cid=%d write err] %v\n", cid, err)
							totalErr.Add(1)
							continue
						}
						totalSent.Add(1)
					}
				}
			}

			if benchMode == "rate" && rateHz > 0 {
				ticker = time.NewTicker(time.Second / time.Duration(rateHz))
				defer ticker.Stop()
			}

			for {
				select {
				case <-stopCh:
					goto done
				default:
				}
				if ticker != nil {
					select {
					case <-stopCh:
						goto done
					case <-ticker.C:
					}
				}

				seq++
				t0 := time.Now()
				binary.BigEndian.PutUint32(sendBuf[bodyOff+4:bodyOff+8], seq)
				binary.BigEndian.PutUint64(sendBuf[bodyOff+8:bodyOff+16], math.Float64bits(float64(t0.UnixNano())/1e6))
				binary.BigEndian.PutUint32(sendBuf[bodyOff+16:bodyOff+20], 0)

				_ = sess.SetDeadline(time.Now().Add(3 * time.Second))
				if _, err := sess.Write(sendBuf); err != nil {
					totalErr.Add(1)
					continue
				}
				totalSent.Add(1)

				if _, err := io.ReadFull(sess, recvBuf); err != nil {
					select {
					case <-stopCh:
						goto done
					default:
					}
					totalErr.Add(1)
					continue
				}
				rttMs := float64(time.Since(t0).Nanoseconds()) / 1e6
				totalRecv.Add(1)
				if len(localRtts) < 50000 {
					localRtts = append(localRtts, rttMs)
				}
				pid := binary.BigEndian.Uint32(recvBuf[bodyOff+16 : bodyOff+20])
				if pid > 0 {
					localPids[pid]++
				}
			}

		done:
			mu.Lock()
			allRtts = append(allRtts, localRtts...)
			for p, c := range localPids {
				workerPids[p] += c
			}
			mu.Unlock()
		}(i)
	}

	time.Sleep(time.Duration(durationSec) * time.Second)
	close(stopCh)
	wg.Wait()
	elapsed := time.Since(start).Seconds()

	sort.Float64s(allRtts)
	pct := func(p float64) float64 {
		if len(allRtts) == 0 {
			return 0
		}
		idx := int(float64(len(allRtts)) * p)
		if idx >= len(allRtts) {
			idx = len(allRtts) - 1
		}
		return allRtts[idx]
	}

	recv := totalRecv.Load()
	sent := totalSent.Load()
	errs := totalErr.Load()
	qps := float64(recv) / elapsed
	payloadMBs := float64(recv*int64(size)) / elapsed / (1024 * 1024)
	fmt.Printf(
		"BENCH mode=%s clients=%d size=%dB crypto=%s fec=%d:%d dur=%.2fs | QPS=%.1f payload=%.2fMB/s (bi=%.2fMB/s) | recv=%d/%d err=%d seqErr=%d payloadErr=%d | RTT p50=%.2fms p95=%.2fms p99=%.2fms max=%.2fms | pids=%v\n",
		benchMode, clients, size, cryptoMode, ds, ps, elapsed, qps, payloadMBs, payloadMBs*2, recv, sent, errs,
		totalSeqErr.Load(), totalPayloadErr.Load(),
		pct(0.50), pct(0.95), pct(0.99), pct(1.0), workerPids,
	)
	return nil
}

func main() {
	mode := flag.String("mode", "golden", "golden|server|client|bench")
	out := flag.String("out", "../fixtures/golden_vectors.json", "output file for golden vectors")
	addr := flag.String("addr", "127.0.0.1:0", "listen or dial address")
	cryptoMode := flag.String("crypto", "none", "none|aes-gcm|aes-cfb|xor")
	keyHex := flag.String("key", "", "hex key")
	pass := flag.String("pass", "demo-pass", "PBKDF2 password when -key is empty")
	salt := flag.String("salt", "demo-salt", "PBKDF2 salt when -key is empty")
	keyLen := flag.Int("key-len", 32, "PBKDF2 key length")
	ds := flag.Int("ds", 0, "FEC data shards")
	ps := flag.Int("ps", 0, "FEC parity shards")
	framed := flag.Bool("framed", true, "use Workerman 4-byte BE total-length Frame framing")
	size := flag.Int("size", 4096, "payload size for client/bench")
	count := flag.Int("count", 5, "message count for client")
	clients := flag.Int("clients", 32, "concurrent clients for bench")
	duration := flag.Int("duration", 8, "duration in seconds for bench")
	benchMode := flag.String("bench-mode", "pingpong", "pingpong|rate")
	rateHz := flag.Int("rate", 30, "per-client rate Hz for bench-mode=rate")
	oob := flag.String("oob", "", "OOB payload to test")
	echoOob := flag.Bool("echo-oob", true, "echo OOB on server")
	flag.Parse()

	if *keyHex == "" && *cryptoMode != "" && *cryptoMode != "none" && (*mode == "server" || *mode == "client") {
		if *cryptoMode == "xor" {
			*keyHex = hex.EncodeToString([]byte(*pass))
		} else {
			*keyHex = hex.EncodeToString(pbkdf2.Key([]byte(*pass), []byte(*salt), 1024, *keyLen, sha1.New))
		}
	}

	var err error
	switch *mode {
	case "golden":
		err = dumpGolden(*out)
	case "server":
		err = runServer(*addr, *cryptoMode, *keyHex, *ds, *ps, *framed, *echoOob)
	case "client":
		err = runClient(*addr, *cryptoMode, *keyHex, *ds, *ps, *framed, *size, *count, *oob)
	case "bench":
		err = runBench(*addr, *cryptoMode, *keyHex, *pass, *salt, *keyLen, *ds, *ps, *framed, *clients, *size, *duration, *benchMode, *rateHz)
	default:
		err = fmt.Errorf("unknown mode: %s", *mode)
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "ERROR:", err)
		os.Exit(1)
	}
}
