<?php

declare(strict_types=1);

use Workerman\Connection\TcpConnection;
use Workerman\Events\Event;
use Workerman\Protocols\Frame;
use Workerman\Worker;

require_once __DIR__ . '/../../vendor/autoload.php';

Worker::$eventLoopClass = Event::class;
Worker::$pidFile = '/tmp/workerman_tcp_baseline.pid';
Worker::$logFile = '/tmp/workerman_tcp_baseline.log';

$worker = new Worker('tcp://[::]:9001');
$worker->name = 'workerman-tcp-baseline';
$worker->count = 4;
$worker->reusePort = true;
$worker->eventLoop = Event::class;
$worker->protocol = Frame::class;

$worker->onWorkerStart = static function (Worker $w): void {
    Worker::safeEcho("[tcp-worker#{$w->id} pid=" . getmypid() . "] ready listen=tcp://[::]:9001\n");
};

$worker->onConnect = static function (TcpConnection $conn): void {
    $stream = $conn->getSocket();
    if (is_resource($stream) && function_exists('socket_import_stream')) {
        $sock = @socket_import_stream($stream);
        if ($sock !== false) {
            @socket_set_option($sock, SOL_TCP, TCP_NODELAY, 1);
        }
    }
};

$worker->onMessage = static function (TcpConnection $conn, string $data): void {
    $conn->send($data);
};

Worker::runAll();
