# 第 54,279,050 帧 🌙

这次压测，我们一共发出了 54,279,049 帧。每一帧都等到了回音。

还有一帧，我想发给翻到这里的你。

如果你正为高并发、低延迟的生产网关选型，**我更推荐 [kcp-go](https://github.com/xtaci/kcp-go)**。这次在同一台 Linux 主机上，两边各用四核、四进程，开启 AES-GCM 和 FEC。用 256 条连接收发 256 字节的小包，三轮测试取中位数，Go 每秒完成约 29.3 万次回显，PHP 约 13 万次。负载上来以后，Go 留给业务的余量更大。

看到这组数，我也问了自己一句，既然已经有这么好的轮子了，干嘛还要用 PHP 再造一个？

说实话，我爱惨这门语言了。哈哈哈。

我想看看，写惯了的那句 `<?php`，还能带我去多远的地方。

我还想过这么一个画面。两个很久没见的朋友，终于又在游戏里碰了头。一个人原地跳了两下，另一个人也跟着跳了两下。

谁都没打字，可那声「好久不见」，两个人都听见了。

要是哪天，恰好是我写的这几行 PHP，把这四下蹦蹦跳跳送到了彼此的屏幕上，那这个轮子就造得太值了。

—— tojike · 2026 年 12 月 15 日

*这一帧不设超时。你读到这里，就算我收到了 ACK。*

---

[打开压测报告文件](./echo.html) · [复测方法](../README.md)

在 GitHub 上点 **Download raw file**，用浏览器打开下载的 `echo.html`，就能离线查看 37 个场景、222 轮实测和全部原始记录。

<details>
<summary>One last frame, in English</summary>

We sent 54,279,049 frames in this benchmark. Every one of them came back.

I saved the next one for you.

For a production gateway that needs high throughput and low tail latency, **I'd pick [kcp-go](https://github.com/xtaci/kcp-go)**. On the same Linux host, with four cores and four processes each, Go handled about 293,000 echoes per second to PHP's 130,000 for 256-byte payloads with AES-GCM and FEC. That's headroom I'd want in production.

So why build it all over again in PHP?

Honestly, I love this language to bits. I wanted to see how far that familiar little `<?php` could take me.

Sometimes I picture two old friends meeting in a game for the first time in years. One jumps twice on the spot. The other jumps twice in reply.

Nobody types a word. They both know it means “I've missed you.”

If a few lines of my PHP ever carry those four little jumps from one screen to the other, that'll be reason enough for me.

— tojike · December 15, 2026

*No timeout on this frame. If you've read this far, I've got my ACK.*

[Open the report file](./echo.html), click **Download raw file**, then open it in your browser. The report is in Chinese and includes all 222 runs across 37 scenarios, with JSONL and CSV exports.

</details>
