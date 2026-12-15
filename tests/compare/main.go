// Linux-only benchmark. The same load generator drives both servers.
package main

import (
	"bytes"
	"context"
	"crypto/pbkdf2"
	"crypto/sha1"
	"encoding/binary"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"math"
	"net"
	"os"
	"os/exec"
	"runtime"
	"slices"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	kcp "github.com/xtaci/kcp-go/v5"
	"golang.org/x/sys/unix"
)

const address = "127.0.0.1:9000"

var (
	server  = flag.Bool("server", false, "start the reference echo server")
	sockets = flag.Int("sockets", 1, "SO_REUSEPORT listeners")
	crypto  = flag.String("crypto", "aes-gcm", "none or aes-gcm")
	ds      = flag.Int("ds", 4, "data shards")
	ps      = flag.Int("ps", 2, "parity shards")
	nc      = flag.Int("nc", 1, "disable congestion control")
	ack     = flag.Bool("ack", true, "immediate ACK")
	clients = flag.Int("clients", 64, "connections")
	size    = flag.Int("size", 256, "application bytes without length prefix")
	hz      = flag.Int("hz", 0, "0 ping-pong, -1 idle, positive fixed frequency")
	seconds = flag.Int("seconds", 3, "measurement interval")
	pids    = flag.String("pids", "", "server process IDs")
	netem   = flag.String("netem", "", "tc netem options on isolated lo")
	ticks   = flag.Int("ticks", 100, "getconf CLK_TCK")
	crypt   kcp.BlockCrypt
)

func check(err error) {
	if err != nil {
		panic(err)
	}
}

func configure(s *kcp.UDPSession) {
	if !s.SetMtu(1400) {
		panic("MTU")
	}
	s.SetStreamMode(true)
	s.SetNoDelay(1, 20, 2, *nc)
	s.SetWindowSize(256, 256)
	s.SetACKNoDelay(*ack)
	s.SetWriteDelay(false)
}

func echo(s *kcp.UDPSession) {
	defer s.Close()
	var head [4]byte
	var frame []byte
	for {
		if _, err := io.ReadFull(s, head[:]); err != nil {
			return
		}
		n := int(binary.BigEndian.Uint32(head[:]))
		if n < 4 || n > 1<<20 {
			panic("invalid frame length")
		}
		if cap(frame) < n {
			frame = make([]byte, n)
		}
		frame = frame[:n]
		copy(frame, head[:])
		if _, err := io.ReadFull(s, frame[4:]); err != nil {
			return
		}
		if _, err := s.Write(frame); err != nil {
			return
		}
	}
}

func serve() {
	cfg := net.ListenConfig{Control: func(_, _ string, c syscall.RawConn) error {
		var optErr error
		err := c.Control(func(fd uintptr) { optErr = unix.SetsockoptInt(int(fd), unix.SOL_SOCKET, unix.SO_REUSEPORT, 1) })
		if err != nil {
			return err
		}
		return optErr
	}}
	for range *sockets {
		udp, err := cfg.ListenPacket(context.Background(), "udp4", address)
		check(err)
		l, err := kcp.ServeConn(crypt, *ds, *ps, udp)
		check(err)
		check(l.SetReadBuffer(4 << 20))
		check(l.SetWriteBuffer(4 << 20))
		go func() {
			for {
				s, err := l.AcceptKCP()
				check(err)
				configure(s)
				go echo(s)
			}
		}()
		fmt.Println("ready listen=", address)
	}
	select {}
}

func read(path string) string {
	b, err := os.ReadFile(path)
	check(err)
	return string(b)
}
func number(s string) int64 { v, err := strconv.ParseInt(s, 10, 64); check(err); return v }
func pss() float64 {
	var kb int64
	for _, pid := range strings.Fields(*pids) {
		for line := range strings.SplitSeq(read("/proc/"+pid+"/smaps_rollup"), "\n") {
			if strings.HasPrefix(line, "Pss:") {
				kb += number(strings.Fields(line)[1])
			}
		}
	}
	if kb <= 0 {
		panic("cannot measure PSS")
	}
	return float64(kb) / 1024
}

type counters struct{ server, client, bytes, packets, udpErrors int64 }

func snapshot() (v counters) {
	for _, pid := range strings.Fields(*pids + " self") {
		s := read("/proc/" + pid + "/stat")
		f := strings.Fields(s[strings.LastIndex(s, ")")+1:])
		cpu := number(f[11]) + number(f[12])
		if pid == "self" {
			v.client = cpu
		} else {
			v.server += cpu
		}
	}
	f := strings.Fields(strings.Split(read("/proc/net/dev"), "lo:")[1])
	v.bytes = number(f[0])
	v.packets = number(f[1])
	for line := range strings.SplitSeq(read("/proc/net/snmp"), "\n") {
		if strings.HasPrefix(line, "Udp: ") && !strings.Contains(line, "InDatagrams") {
			f := strings.Fields(line)
			v.udpErrors = number(f[3]) + number(f[6])
		}
	}
	return
}

func packet(id int) []byte {
	b := make([]byte, *size+4)
	for i := range b {
		b[i] = byte(i*31 + 17*id)
	}
	binary.BigEndian.PutUint32(b, uint32(len(b)))
	binary.BigEndian.PutUint32(b[4:], uint32(id))
	return b
}
func stamp(b []byte, seq int) { binary.BigEndian.PutUint64(b[8:], uint64(seq)) }

type sample struct {
	sent, inTime, ioErrors, bad, over50 int
	rtts, late                          []int64
}

func (r *sample) record(a, b []byte, start, finish, stop time.Time) {
	if !bytes.Equal(a, b) {
		r.bad++
		return
	}
	if finish.Before(stop) {
		r.inTime++
	}
	d := finish.Sub(start)
	r.rtts = append(r.rtts, d.Nanoseconds())
	if d > 50*time.Millisecond {
		r.over50++
	}
}

func ping(s *kcp.UDPSession, id int, end time.Time, r *sample) {
	b := packet(id)
	resp := make([]byte, len(b))
	for seq := 1; ; seq++ {
		stamp(b, seq)
		t := time.Now()
		if !t.Before(end) {
			return
		}
		if _, err := s.Write(b); err != nil {
			r.ioErrors++
			return
		}
		r.sent++
		if _, err := io.ReadFull(s, resp); err != nil {
			r.ioErrors++
			return
		}
		r.record(b, resp, t, time.Now(), end)
	}
}

// A separate reader keeps scheduling independent of the previous response.
// Missed slots remain visible as planned - sent. Record scheduling lag separately.
func paced(s *kcp.UDPSession, id int, start, end time.Time, r *sample) {
	n := *seconds * *hz
	starts := make(chan time.Time, n)
	var reader sync.WaitGroup
	reader.Go(func() {
		expected := packet(id)
		resp := make([]byte, len(expected))
		seq := 0
		for t := range starts {
			seq++
			stamp(expected, seq)
			if _, err := io.ReadFull(s, resp); err != nil {
				r.ioErrors++
				return
			}
			r.record(expected, resp, t, time.Now(), end)
		}
	})
	b := packet(id)
	failed := false
	for j := 0; j < n; j++ {
		due := start.Add(time.Duration(j*(*clients)+id) * time.Second / time.Duration(*clients**hz))
		time.Sleep(time.Until(due))
		stamp(b, j+1)
		now := time.Now()
		if !now.Before(end) {
			break
		}
		r.late = append(r.late, now.Sub(due).Nanoseconds())
		starts <- now
		if _, err := s.Write(b); err != nil {
			failed = true
			break
		}
		r.sent++
	}
	close(starts)
	reader.Wait()
	if failed {
		r.ioErrors++
	}
}
func pct(xs []int64, q int) float64 {
	if len(xs) == 0 {
		return 0
	}
	return math.Round(float64(xs[(len(xs)*q+99)/100-1])/100) / 1e4
}
func tc(args string) string {
	b, err := exec.Command("tc", strings.Fields(args)...).CombinedOutput()
	if err != nil {
		panic(string(b) + err.Error())
	}
	return strings.TrimSpace(string(b))
}

func run() {
	base := pss()
	remote, err := net.ResolveUDPAddr("udp4", address)
	check(err)
	conns := make([]*kcp.UDPSession, *clients)
	for i := range conns {
		udp, err := net.ListenUDP("udp4", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1), Port: 20000 + i})
		check(err)
		s, err := kcp.NewConn4(uint32(100000+i), remote, crypt, *ds, *ps, true, udp)
		check(err)
		configure(s)
		conns[i] = s
	}

	var group sync.WaitGroup
	warm := time.Now().Add(900 * time.Millisecond)
	for id, s := range conns {
		group.Go(func() {
			check(s.SetDeadline(warm.Add(4 * time.Second)))
			r := sample{}
			if *hz == 0 {
				ping(s, id, warm, &r)
			} else {
				time.Sleep(time.Duration(id) * 500 * time.Millisecond / time.Duration(*clients))
				b := packet(id)
				resp := make([]byte, len(b))
				for j := 0; j < 4; j++ {
					stamp(b, j)
					_, err := s.Write(b)
					check(err)
					_, err = io.ReadFull(s, resp)
					check(err)
					if !bytes.Equal(b, resp) {
						panic("warmup integrity")
					}
				}
			}
			if r.bad+r.ioErrors != 0 {
				panic("warmup failed")
			}
		})
	}
	group.Wait()
	time.Sleep(time.Until(warm.Add(60 * time.Millisecond)))
	if *netem != "" {
		tc("qdisc add dev lo root netem limit 10000 " + *netem)
		defer tc("qdisc del dev lo root")
	}
	warmed := pss()
	rs := make([]sample, len(conns))
	start := time.Now().Add(80 * time.Millisecond)
	end := start.Add(time.Duration(*seconds) * time.Second)
	for id, s := range conns {
		check(s.SetDeadline(end.Add(4 * time.Second)))
		if *hz != -1 {
			group.Go(func() {
				if *hz > 0 {
					paced(s, id, start, end, &rs[id])
					return
				}
				time.Sleep(time.Until(start))
				ping(s, id, end, &rs[id])
			})
		}
	}
	time.Sleep(time.Until(start.Add(-2 * time.Millisecond)))
	before := snapshot()
	time.Sleep(time.Until(end))
	after := snapshot()
	group.Wait()
	drain := time.Since(end).Seconds() * 1000
	final := pss()
	qdisc := tc("-s qdisc show dev lo")
	var n sample
	for _, r := range rs {
		n.sent += r.sent
		n.inTime += r.inTime
		n.bad += r.bad
		n.ioErrors += r.ioErrors
		n.over50 += r.over50
		n.rtts = append(n.rtts, r.rtts...)
		n.late = append(n.late, r.late...)
	}
	slices.Sort(n.rtts)
	slices.Sort(n.late)
	qps := float64(n.inTime) / float64(*seconds)
	cpuScale := 100 / float64(*ticks**seconds)
	check(json.NewEncoder(os.Stdout).Encode(map[string]any{
		"planned": max(0, *hz) * (*clients) * (*seconds), "sent": n.sent, "received": len(n.rtts),
		"inWindow": n.inTime, "bad": n.bad, "ioErrors": n.ioErrors, "over50": n.over50,
		"p50": pct(n.rtts, 50), "p95": pct(n.rtts, 95), "p99": pct(n.rtts, 99), "max": pct(n.rtts, 100),
		"lag99": pct(n.late, 99), "drainMs": drain, "qps": qps, "mibSec": qps * float64(*size) / (1 << 20),
		"serverCPU": float64(after.server-before.server) * cpuScale, "clientCPU": float64(after.client-before.client) * cpuScale,
		"clientCores": runtime.GOMAXPROCS(0), "baselineMiB": base, "warmMiB": warmed, "endMiB": final,
		"ipBytes": after.bytes - before.bytes, "ipPackets": after.packets - before.packets, "udpErrors": after.udpErrors - before.udpErrors, "qdisc": qdisc,
	}))
}

func main() {
	flag.Parse()
	if *crypto == "aes-gcm" {
		key, err := pbkdf2.Key(sha1.New, "demo-pass", []byte("demo-salt"), 1024, 32)
		check(err)
		crypt, err = kcp.NewAESGCMCrypt(key)
		check(err)
	} else if *crypto != "none" {
		panic("unknown cipher")
	}
	if *server {
		serve()
	} else {
		run()
	}
}
