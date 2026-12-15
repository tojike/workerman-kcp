# workerman-kcp 与 xtaci/kcp-go 服务端对比

2026-12-15 的[最后一帧](./54279050/)里留着当时的压测报告和原始记录。可以在浏览器中导出 JSONL 或 CSV。复测会生成新的 JSONL 文件，保留原有快照。

## 复测

从仓库根目录使用 PowerShell 7、Go 1.26.2+、Docker Linux amd64 容器。运行环境需要 CPU 0–13 可用。镜像构建需要联网，测量容器只使用自己的回环设备。首次运行先构建仓库的服务端镜像。

```powershell
docker build -f docker/Dockerfile -t docker-kcp-server:latest .
./tests/compare/run.ps1 -Only base,loss -Rounds 1 -Output ./smoke.jsonl
./tests/compare/run.ps1 -Output ./results.jsonl
```

完整矩阵在 [run.php](run.php) 中。默认每个场景两端各跑三轮，交替先后顺序。每轮重启服务端进程和客户端，按行保存。压测使用独立 Go 模块，不会使用互通测试所依赖的本地 kcp-go 副本。Docker 容器仅在自身网络命名空间中用 NET_ADMIN 配置 netem。不要在宿主网络中直接运行二进制。

- 服务器 CPU 0 或 0–3，客户端 CPU 4–13，Workerman Worker 数与监听器数一致。Go 默认一个进程，GOMAXPROCS 等于核心数。quadProc 和 plainProc 将 Go 切换为四个独立进程，各使用一个监听器、GOMAXPROCS=1。
- 原始数据中的 case.hz 为 0 表示每连接一次只等一个回包，正数表示各连接独立定频，-1 表示已完成预热的连接静置。正式测量从所有连接热身完成后开始。netem 在预热后启用，按单向应用，丢包随机轨迹不固定。
- planned 仅对定频有意义。sent 为成功写入数，received 为通过校验的回包数，inWindow 只统计正式窗口内的有效回包。定频漏发等于 planned 减 sent。停发后最多等 4 秒，超时按连接记入 ioErrors，未有效回收帧数等于 sent 减 received。
- RTT 与客户端发包调度偏差 lag99 均为毫秒。over50 统计有效回包中 RTT 超过 50 ms 的数量。空闲行的延迟与吞吐字段在原始文件中为零，不参与活跃场景统计。
- serverCPU 与 clientCPU 为窗口附近两次 /proc 采样的 CPU 百分比，100 代表一个逻辑核。baselineMiB、warmMiB、endMiB 依次表示服务进程启动、预热后、回收在途消息后的 PSS，不包含客户端。
- ipBytes 和 ipPackets 取回环 RX 差值，包含请求和响应。udpErrors 为命名空间 UDP InErrors 与 SndbufErrors 的增量，qdisc 为该轮收尾时的 tc 输出。二者与应用层校验失败是不同指标。
