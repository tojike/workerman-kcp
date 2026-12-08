module workerman-kcp-interop

go 1.26.2

require (
	github.com/klauspost/reedsolomon v1.14.2
	github.com/xtaci/kcp-go/v5 v5.0.0
	golang.org/x/crypto v0.60.0
)

require (
	github.com/emmansun/gmsm v0.45.5 // indirect
	github.com/juju/ratelimit v1.0.2 // indirect
	github.com/klauspost/cpuid/v2 v2.4.2 // indirect
	github.com/kr/pretty v0.3.1 // indirect
	github.com/pion/transport/v5 v5.1.6 // indirect
	github.com/pkg/errors v0.9.1 // indirect
	github.com/puzpuzpuz/xsync/v4 v4.5.1 // indirect
	github.com/xtaci/xlib-go v1.0.1-0.20261206105014-9b72917b58af // indirect
	golang.org/x/net v0.63.0 // indirect
	golang.org/x/sys v0.50.0 // indirect
)

replace github.com/xtaci/kcp-go/v5 => ../../../kcp-go
