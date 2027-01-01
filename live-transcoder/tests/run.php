<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Streaming\Contract\ChannelConfig;
use Streaming\Contract\ProcessSpec;
use Streaming\Contract\RuntimeContext;
use Streaming\Contract\TaskPlan;
use Streaming\Infrastructure\ProcessBackend;
use Streaming\Infrastructure\ProfileRegistry;
use Streaming\Infrastructure\StateStore;
use Streaming\Kernel\ConfigLoader;
use Streaming\Kernel\PluginRegistry;
use Streaming\Kernel\PreflightRunner;
use Streaming\Kernel\Planner;
use Streaming\Kernel\Supervisor;

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/tva-test-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

$pass = 0;
$fail = 0;
$httpProc = null;
$controlProc = null;

function check(bool $condition, string $name, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo "PASS  {$name}\n";
    } else {
        $fail++;
        echo "FAIL  {$name}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

function rmTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        rmTree($path . '/' . $item);
    }
    @rmdir($path);
}

/**
 * 测试用 HTTP 客户端：不跟随重定向，手工维护 cookie。
 *
 * @param array<string,string> $headers
 * @param array<string,string> $jar
 * @return array{status:int,headers:array<string,string>,body:string}
 */
function httpRequest(string $method, string $url, array $headers = [], ?string $body = null, array &$jar = []): array
{
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    if ($jar !== []) {
        $cookies = [];
        foreach ($jar as $name => $value) {
            $cookies[] = $name . '=' . $value;
        }
        $lines[] = 'Cookie: ' . implode('; ', $cookies);
    }
    $options = [
        'method' => $method,
        'timeout' => 10,
        'ignore_errors' => true,
        'follow_location' => 0,
        'header' => implode("\r\n", $lines),
    ];
    if ($body !== null) {
        $options['content'] = $body;
    }
    $raw = @file_get_contents($url, false, stream_context_create(['http' => $options]));
    $status = 0;
    $parsed = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
            $status = (int)$m[1];
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $pos)));
        $value = trim(substr($line, $pos + 1));
        $parsed[$name] = isset($parsed[$name]) ? $parsed[$name] . ', ' . $value : $value;
    }
    if (isset($parsed['set-cookie'])) {
        foreach (explode(',', $parsed['set-cookie']) as $item) {
            $pair = trim(explode(';', $item)[0]);
            $eq = strpos($pair, '=');
            if ($eq > 0) {
                $jar[substr($pair, 0, $eq)] = substr($pair, $eq + 1);
            }
        }
    }
    return ['status' => $status, 'headers' => $parsed, 'body' => (string)$raw];
}

/**
 * 响应体是否泄漏了 PHP 错误或内部实现细节。
 */
function httpBodyLeaksInternal(string $body): bool
{
    return preg_match(
        '/\b(?:Warning|Notice|Deprecated|Fatal error|Parse error|Uncaught|Stack trace|Undefined array key)\b/',
        $body
    ) === 1;
}

/**
 * 解析可用的 PHP CLI / FrankenPHP 可执行文件（HTTP 与控制面 stub 共用）。
 */
function phpCliBinary(): string
{
    $candidates = [];
    $explicit = (string)getenv('TVA_TEST_PHP');
    if ($explicit !== '') {
        $candidates[] = $explicit;
    }
    if (PHP_BINARY !== '') {
        $candidates[] = PHP_BINARY;
    }
    if (is_readable('/proc/self/exe')) {
        $candidates[] = (string)readlink('/proc/self/exe');
    }
    foreach ($candidates as $candidate) {
        if (!preg_match('/^(?:php\d*(?:\.\d+)*(?:\.exe)?|frankenphp)$/', strtolower(basename($candidate)))) {
            continue;
        }
        if (!is_executable($candidate)) {
            continue;
        }
        return $candidate;
    }
    throw new \RuntimeException('找不到可用的 PHP CLI / FrankenPHP 可执行文件（可用 TVA_TEST_PHP 指定）');
}

/** 申请一个空闲本地端口。 */
function freePort(): int
{
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($socket)) {
        throw new \RuntimeException('无法分配测试端口: ' . $errstr);
    }
    $name = (string)stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int)substr($name, (int)strrpos($name, ':') + 1);
    if ($port <= 0) {
        throw new \RuntimeException('测试端口无效');
    }
    return $port;
}

/**
 * 启动控制面 stub（真实 ControlServer 进程），让 HTTP 用例能走 config.save。
 *
 * @return resource|null
 */
function startControlStub(string $root, int $port, string $log)
{
    $env = getenv();
    $env['TVA_TEST_ROOT'] = $root;
    $env['TVA_TEST_CONTROL_PORT'] = (string)$port;
    $binary = phpCliBinary();
    // FrankenPHP 需要 `php-cli` 子命令；普通 php 直接执行脚本。
    $command = preg_match('/^(?:php\d*(?:\.\d+)*)(?:\.exe)?$/', strtolower(basename($binary))) === 1
        ? [$binary, dirname(__FILE__) . '/control_stub.php']
        : [$binary, 'php-cli', dirname(__FILE__) . '/control_stub.php'];
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $descriptors = [
        0 => ['file', $null, 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ];
    $proc = @proc_open($command, $descriptors, $pipes, $root, $env);
    if (!is_resource($proc)) {
        throw new \RuntimeException('无法启动控制面 stub');
    }
    return $proc;
}

/**
 * 启动测试 HTTP 服务，返回 [进程句柄, 端口]。
 *
 * 两边都能跑：
 * - 普通 PHP CLI → `php -S` 直接用 http_router.php 作路由；
 * - FrankenPHP（WSL 里的测试机只有它）→ `frankenphp php-server`，
 *   临时站点根放一个 index.php 转发到 http_router.php。
 * 也可以用 TVA_TEST_PHP 显式指定可执行文件。
 *
 * @param array<string,string> $extraEnv 追加给服务进程的环境变量
 * @return array{0:resource|null,1:int}
 */
function startHttpServer(string $root, string $router, string $log, array $extraEnv = []): array
{
    $port = freePort();

    $env = getenv();
    $env['TVA_TEST_ROOT'] = $root;
    $env['TVA_TEST_PORT'] = (string)$port;
    foreach ($extraEnv as $key => $value) {
        $env[$key] = $value;
    }
    $binary = phpCliBinary();
    $base = strtolower(basename($binary));
    if (preg_match('/^php(\d+(\.\d+)*)?(\.exe)?$/', $base) === 1) {
        $command = [$binary, '-S', '127.0.0.1:' . $port, $router];
    } else {
        $htdocs = $root . '/htdocs';
        @mkdir($htdocs, 0700, true);
        file_put_contents($htdocs . '/index.php', "<?php\nrequire " . var_export($router, true) . ";\n");
        $command = [$binary, 'php-server', '--listen', '127.0.0.1:' . $port, '--root', $htdocs];
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ];
    try {
        $proc = proc_open($command, $descriptors, $pipes, $root, $env);
    } catch (\Throwable $e) {
        throw new \RuntimeException('无法启动测试 HTTP 服务（' . implode(' ', $command) . '）：' . $e->getMessage(), 0, $e);
    }
    if (!is_resource($proc)) {
        throw new \RuntimeException('无法启动测试 HTTP 服务（' . implode(' ', $command) . '）');
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    return [$proc, $port];
}

/**
 * 启动协议探测测试桩（RTSP/RTMP/HTTP 同端口），返回进程句柄。
 *
 * @return resource
 */
function startProbeServer(int $port, string $log)
{
    $env = getenv();
    $env['TVA_TEST_PROBE_PORT'] = (string)$port;
    $binary = phpCliBinary();
    $command = preg_match('/^(?:php\d*(?:\.\d+)*)(?:\.exe)?$/', strtolower(basename($binary))) === 1
        ? [$binary, dirname(__FILE__) . '/probe_server.php']
        : [$binary, 'php-cli', dirname(__FILE__) . '/probe_server.php'];
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $proc = @proc_open(
        $command,
        [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        throw new \RuntimeException('无法启动协议探测测试桩');
    }
    return $proc;
}

/**
 * 停止测试 HTTP 服务，避免残留进程。
 *
 * @param resource|null $proc
 */
function stopHttpServer($proc): void
{
    if (!is_resource($proc)) {
        return;
    }
    $status = proc_get_status($proc);
    if (($status['running'] ?? false) === true) {
        proc_terminate($proc);
        for ($i = 0; $i < 50; $i++) {
            usleep(100000);
            $status = proc_get_status($proc);
            if (($status['running'] ?? false) === false) {
                break;
            }
        }
        if ((proc_get_status($proc)['running'] ?? false) === true) {
            proc_terminate($proc, 9);
        }
    }
    proc_close($proc);
}

// 短码方案（T4-69/T4-70）不再需要 RSA/长码辅助函数：固定向量与 MAC 重算见文件末尾授权段。

try {
    $loader = new ConfigLoader();
    $channel = $loader->loadFile($root . '/config/tvlist/example.tvlist');
    check($channel->name === 'example', 'config name');
    check($channel->type === 'transcode', 'config type');
    check(count($channel->get('inputs', [])) === 1, 'config input');
    check(strlen($channel->digest) === 64, 'config digest');

    $registry = PluginRegistry::fromFile($root . '/config/plugins.php');
    $planner = new Planner($registry, new \Streaming\Kernel\ConfigValidator());
    $context = new RuntimeContext(
        root: $root,
        paths: [
            'config' => $root . '/config',
            'encoding_params' => $root . '/config/encoding-params',
            'tvlist' => $root . '/config/tvlist',
        ],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $plan = $planner->plan($channel, $context);
    check($plan->kind === 'service', 'plan kind');
    check(count($plan->processes) === 1, 'plan process count');
    $argv = $plan->processes[0]->argv;
    check(in_array('-f', $argv, true) && in_array('hls', $argv, true), 'plan hls args');
    // W68：默认 initTime=1s 生效时 hls_flags 不再含 append_list（ffmpeg 的 append_list 与 hls_init_time 不兼容）。
    check(
        in_array('omit_endlist+delete_segments+temp_file+independent_segments', $argv, true)
            && in_array('-hls_init_time', $argv, true)
            && in_array('-force_key_frames', $argv, true),
        'plan hls fast start default'
    );
    // W65：过期切片自动删除（默认开启），列表之外多留 deleteThreshold（默认 3）个片段。
    $delThresholdAt = array_search('-hls_delete_threshold', $argv, true);
    check(
        $delThresholdAt !== false && (string)($argv[$delThresholdAt + 1] ?? '') === '3',
        'w65 hls delete threshold default 3',
        $delThresholdAt === false ? 'missing' : (string)($argv[$delThresholdAt + 1] ?? '')
    );
    $hasSegmentPattern = false;
    foreach ($argv as $arg) {
        if (is_string($arg) && str_contains($arg, '%06d.ts')) {
            $hasSegmentPattern = true;
            break;
        }
    }
    check($hasSegmentPattern, 'plan segment placeholder');

    // W36/T4-77：ffmpeg 日志级别（运行设置 log_ffmpeg_level）——默认 info，可切 trace，非法回落。
    $logLevelAt = array_search('-loglevel', $argv, true);
    check(
        $logLevelAt !== false && (string)($argv[$logLevelAt + 1] ?? '') === 'info',
        'w36 default loglevel info'
    );
    $infoContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config/encoding-params', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        logFfmpegLevel: 'info',
    );
    $infoArgv = $planner->plan($channel, $infoContext)->processes[0]->argv;
    $infoAt = array_search('-loglevel', $infoArgv, true);
    check(
        $infoAt !== false && (string)($infoArgv[$infoAt + 1] ?? '') === 'info',
        'w36 info loglevel applied'
    );
    $traceContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config/encoding-params', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        logFfmpegLevel: 'trace',
    );
    $traceArgv = $planner->plan($channel, $traceContext)->processes[0]->argv;
    $traceAt = array_search('-loglevel', $traceArgv, true);
    check(
        $traceAt !== false && (string)($traceArgv[$traceAt + 1] ?? '') === 'trace',
        't477 trace loglevel applied'
    );
    $badContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config/encoding-params', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        logFfmpegLevel: 'loud',
    );
    $badArgv = $planner->plan($channel, $badContext)->processes[0]->argv;
    $badAt = array_search('-loglevel', $badArgv, true);
    check(
        $badAt !== false && (string)($badArgv[$badAt + 1] ?? '') === 'info',
        'w36 invalid loglevel falls back to info'
    );
    check(
        \Streaming\Contract\RuntimeContext::FFMPEG_LOG_LEVELS === ['error', 'warning', 'info', 'verbose', 'debug', 'trace']
            && \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL === 'info'
            && \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_FULL === true,
        'w36 loglevel whitelist and default'
    );
    // T4-77：默认完整输出（full=true 时不传 -hide_banner/-nostats，保留进度统计）。
    check(
        !in_array('-hide_banner', $argv, true) && !in_array('-nostats', $argv, true),
        't477 default full output omits hide_banner and nostats'
    );
    // GOP 跟随切片时长：segment=2、fps=25 → -g 50，否则编码器默认关键帧间隔会让切片变成 10 秒。
    $gopIndex = array_search('-g', $argv, true);
    check($gopIndex !== false && (string)($argv[$gopIndex + 1] ?? '') === '50', 'plan gop follows segment');
    check($plan->warnings() !== [], 'plan capability warning');

    // T4-24：测试信号（lavfi 彩条 + 时间码 + 可选正弦音）。
    $testRaw = <<<'TV'
#type transcode
#inputs.0.kind test
#inputs.0.test.pattern smptebars
#inputs.0.test.size 1280x720
#inputs.0.test.rate 25
#inputs.0.test.audio sine
#inputs.0.test.frequency 880
#inputs.0.test.timecode true
#outputs.0.name hls
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path /tmp/tva/testsig
#outputs.0.segment 2
TV;
    $testConfig = $loader->loadString($testRaw, 'testsig', '');
    $testPlan = $planner->plan($testConfig, $context);
    $testArgv = $testPlan->processes[0]->argv;
    $lavfiAt = array_search('-f', $testArgv, true);
    check($lavfiAt !== false && (string)($testArgv[$lavfiAt + 1] ?? '') === 'lavfi', 't424 test signal uses lavfi');
    $testSource = (string)($testArgv[$lavfiAt + 3] ?? '');
    check(str_contains($testSource, 'smptebars=size=1280x720:rate=25') && str_contains($testSource, 'drawtext'), 't424 test signal pattern + timecode');
    check(str_contains($testSource, 'fontsize=32'), 't424 timecode drawtext args');
    check(str_contains(implode(' ', $testArgv), 'sine=frequency=880:sample_rate=48000'), 't424 test audio input');
    check(in_array('1:a:0?', $testArgv, true), 't424 audio maps to sine input');
    check(($testPlan->meta['source_pool'][0]['kind'] ?? '') === 'test', 't424 source pool kind test');

    // T4-25：本地文件源 + loop。
    $filePath = $tmp . '/source.mp4';
    file_put_contents($filePath, 'fake');
    $fileRaw = "#type transcode\n#inputs.0.url {$filePath}\n#inputs.0.loop true\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/file\n";
    $fileConfig = $loader->loadString($fileRaw, 'fileloop', '');
    $filePlan = $planner->plan($fileConfig, $context);
    $fileArgv = $filePlan->processes[0]->argv;
    $loopAt = array_search('-stream_loop', $fileArgv, true);
    check($loopAt !== false && (string)($fileArgv[$loopAt + 1] ?? '') === '-1', 't425 local file loop');
    check(in_array('-re', $fileArgv, true), 't425 local file read rate');
    check(in_array($filePath, $fileArgv, true), 't425 local file path passthrough');

    $missingRaw = "#type transcode\n#inputs.0.url {$tmp}/no-such-file.mp4\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/file2\n";
    $missingCode = '';
    try {
        $planner->plan($loader->loadString($missingRaw, 'missing', ''), $context);
    } catch (\Throwable $e) {
        $missingCode = $e->getMessage();
    }
    check(str_contains($missingCode, '本地文件不存在'), 't425 missing local file is fatal');

    $fontRaw = "#type transcode\n#inputs.0.kind test\n#inputs.0.test.pattern testsrc2\n"
        . "#inputs.0.test.timecode true\n#inputs.0.test.fontFile {$tmp}/no-font.ttf\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/font\n";
    $fontCode = '';
    try {
        $planner->plan($loader->loadString($fontRaw, 'font', ''), $context);
    } catch (\Throwable $e) {
        $fontCode = $e->getMessage();
    }
    check(str_contains($fontCode, '字体文件'), 't424 missing font is fatal');
    check(!str_contains($fontCode, '至少需要一个输入源'), 't424 missing font does not add generic input error');

    // 测试信号预检：需要 lavfi 解复用器 + 源滤镜 + drawtext + sine。
    $capIndex = new \Streaming\Kernel\CapabilityIndex(
        encoders: ['libx264' => true, 'aac' => true],
        filters: ['smptebars' => true, 'drawtext' => true, 'sine' => true, 'testsrc2' => true],
        muxers: ['hls' => true],
        demuxers: ['lavfi' => true],
        available: true,
    );
    check(($capIndex->summary()['demuxers'] ?? -1) === 1, 't419 capability summary demuxers');
    $capContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: $capIndex,
    );
    $testPlan2 = $planner->plan($testConfig, $capContext);
    $preflightResults = (new PreflightRunner())->run($testPlan2, $capContext);
    $checks = array_column($preflightResults, 'ok', 'check');
    check(($checks['demuxer'] ?? false) === true && ($checks['filter'] ?? false) === true, 't424 test signal preflight ok');
    $noFilterIndex = new \Streaming\Kernel\CapabilityIndex(
        encoders: ['libx264' => true, 'aac' => true],
        muxers: ['hls' => true],
        demuxers: ['lavfi' => true],
        available: true,
    );
    $noFilterContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: $noFilterIndex,
    );
    $preflightFatal = false;
    try {
        (new PreflightRunner())->run($planner->plan($testConfig, $noFilterContext), $noFilterContext);
    } catch (\Streaming\Kernel\PreflightException $e) {
        $preflightFatal = true;
    }
    check($preflightFatal, 't424 missing test filter blocks preflight');

    $wizardTestHtml = \Streaming\Http\View::editChannel('testsig', ['raw' => $testRaw, 'digest' => 'd'], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(str_contains($wizardTestHtml, '"kind":"test"') && str_contains($wizardTestHtml, '"pattern":"smptebars"'), 't424 wizard test input fields');

    // T4-33：协议覆盖与高级参数。
    $protoRaw = "#type transcode\n#inputs.0.url rtsp://10.0.0.9/live\n#inputs.0.format rtsp\n"
        . "#inputs.0.rtspTransport udp\n#inputs.0.timeout 30\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/proto\n";
    $protoArgv = implode(' ', $planner->plan($loader->loadString($protoRaw, 'proto', ''), $context)->processes[0]->argv);
    check(str_contains($protoArgv, '-rtsp_transport udp') && str_contains($protoArgv, '-rw_timeout 30000000'), 't433 input protocol advanced args');
    $udpRaw = "#type transcode\n#inputs.0.url udp://127.0.0.1:5000\n#inputs.0.bufferSize 1048576\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/udp\n";
    $udpArgv = implode(' ', $planner->plan($loader->loadString($udpRaw, 'udp', ''), $context)->processes[0]->argv);
    check(str_contains($udpArgv, '-buffer_size 1048576'), 't433 udp buffer size');
    $badProto = '';
    try {
        $planner->plan($loader->loadString("#type transcode\n#inputs.0.url rtsp://x\n#inputs.0.format nope\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/x\n", 'badproto', ''), $context);
    } catch (\Throwable $e) {
        $badProto = $e->getMessage();
    }
    check(str_contains($badProto, '不支持的协议'), 't433 unknown protocol rejected');

    // T4-34：多输入角色（video + audio）与顺序重试标记。
    $roleAudio = $tmp . '/role-audio.mp4';
    file_put_contents($roleAudio, 'fake');
    $rolesRaw = "#type transcode\n#inputs.0.url rtsp://10.0.0.9/v\n#inputs.0.role video\n"
        . "#inputs.1.url {$roleAudio}\n#inputs.1.role audio\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/roles\n";
    $rolesPlan = $planner->plan($loader->loadString($rolesRaw, 'roles', ''), $context);
    $rolesArgv = $rolesPlan->processes[0]->argv;
    check(count(array_keys($rolesArgv, '-i', true)) === 2, 't434 multiple inputs in argv');
    check(in_array('1:a:0?', $rolesArgv, true), 't434 audio role mapped');
    check(($rolesPlan->meta['source_pool'][1]['role'] ?? '') === 'audio', 't434 source pool role');
    $sequentialRaw = "#type transcode\n#inputs.0.url rtsp://10.0.0.9/v\n#inputs.0.failover.mode sequential\n"
        . "#inputs.1.url {$roleAudio}\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/seq\n";
    $sequentialPlan = $planner->plan($loader->loadString($sequentialRaw, 'seq', ''), $context);
    check(count(array_keys($sequentialPlan->processes[0]->argv, '-i', true)) === 1, 't434 sequential uses active input only');
    check(($sequentialPlan->processes[0]->labels['failoverMode'] ?? '') === 'sequential', 't434 failover label');

    // T4-34：failover.mode 频道级默认（文档写法 #failover.mode sequential），输入级可覆盖。
    $channelSeqRaw = "#type transcode\n#failover.mode sequential\n#inputs.0.url rtsp://10.0.0.9/v\n"
        . "#inputs.1.url {$roleAudio}\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/chseq\n";
    $channelSeqPlan = $planner->plan($loader->loadString($channelSeqRaw, 'chseq', ''), $context);
    check(count(array_keys($channelSeqPlan->processes[0]->argv, '-i', true)) === 1, 't434 channel-level sequential uses one input');
    check(($channelSeqPlan->meta['source_pool'][1]['failover'] ?? '') === 'sequential', 't434 channel failover inherited by inputs');
    $channelFailoverRaw = str_replace('#failover.mode sequential', '#failover.mode failover', $channelSeqRaw);
    $channelFailoverPlan = $planner->plan($loader->loadString($channelFailoverRaw, 'chfo', ''), $context);
    check(count(array_keys($channelFailoverPlan->processes[0]->argv, '-i', true)) === 1, 't434 channel-level failover uses standby inputs only');
    $channelOffRaw = str_replace('#failover.mode sequential', '#failover.mode off', $channelSeqRaw);
    $channelOffPlan = $planner->plan($loader->loadString($channelOffRaw, 'choff', ''), $context);
    check(count(array_keys($channelOffPlan->processes[0]->argv, '-i', true)) === 1, 't434 channel-level off uses first input only');
    $badChannelMode = '';
    try {
        $planner->plan($loader->loadString(str_replace('#failover.mode sequential', '#failover.mode nope', $channelSeqRaw), 'chbad', ''), $context);
    } catch (\Throwable $e) {
        $badChannelMode = $e->getMessage();
    }
    check(str_contains($badChannelMode, 'failover.mode 只能是 none/off/failover/sequential'), 't434 invalid channel failover mode rejected');
    // 多视频角色提示：两路都默认 video 时给出可操作 warning。
    $roleWarnPlan = $planner->plan($loader->loadString(
        "#type transcode\n#inputs.0.url rtsp://10.0.0.9/v\n#inputs.1.url {$roleAudio}\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/rolewarn\n",
        'rolewarn', ''
    ), $context);
    $roleWarnCodes = array_map(static fn (array $w): string => (string)($w['code'] ?? ''), $roleWarnPlan->warnings());
    check(in_array('inputs.role.multiple_video', $roleWarnCodes, true), 't434 multiple video roles warning');

    // T4-35/T4-36：默认输出路径/自动命名/image2/极简模式。
    $mediaCtx = new RuntimeContext(
        root: $tmp,
        paths: ['config' => $root . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist', 'media' => $tmp . '/media-auto'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $autoRaw = "#type transcode\n#hls.simple true\n#inputs.0.url rtsp://x\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n";
    $autoPlan = $planner->plan($loader->loadString($autoRaw, 'autoout', ''), $mediaCtx);
    $autoProcess = $autoPlan->processes[0];
    check(($autoProcess->labels['segmentDuration'] ?? '') === '10', 't436 simple mode default segment');
    check(str_contains(implode(' ', $autoProcess->argv), 'media-auto/autoout'), 't435 default output path uses channel id');
    check(str_contains(implode(' ', $autoProcess->argv), '-hls_time 10'), 't436 simple mode argv');
    $explicitSegRaw = "#type transcode\n#hls.simple true\n#inputs.0.url rtsp://x\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.segment 15\n#outputs.0.list 6\n";
    $explicitSegPlan = $planner->plan($loader->loadString($explicitSegRaw, 'autoseg15', ''), $mediaCtx);
    $explicitSegProcess = $explicitSegPlan->processes[0];
    check(
        ($explicitSegProcess->labels['segmentDuration'] ?? '') === '15'
            && str_contains(implode(' ', $explicitSegProcess->argv), '-hls_time 15')
            && !str_contains(implode(' ', $explicitSegProcess->argv), '-hls_time 10'),
        '2026-12-24 explicit segment 15 overrides default 10'
    );
    $autoArgv = implode(' ', $autoProcess->argv);
    check(str_contains($autoArgv, '/playlist.m3u8') && !str_contains($autoArgv, 'master.m3u8'), 't435 single hls argv uses playlist.m3u8');
    $autoAlias = null;
    foreach ($autoProcess->prepare as $step) {
        if (($step['kind'] ?? '') === 'alias') {
            $autoAlias = $step;
        }
    }
    check(
        ($autoAlias['target'] ?? '') === 'playlist.m3u8'
            && str_ends_with((string)($autoAlias['link'] ?? ''), '/master.m3u8'),
        't435 single hls gets master.m3u8 compatibility alias'
    );

    // T4-35 第二步：ABR 单进程 -var_stream_map（一个 ffmpeg 出多档 + 真实 master.m3u8）。
    $abrRaw = "#type transcode\n#inputs.0.url rtsp://x\n"
        . "#outputs.0.type hls\n#outputs.0.path /tmp/tva/abr\n"
        . "#outputs.0.abr.enabled true\n"
        . "#outputs.0.abr.renditions.0.profile h264-720\n"
        . "#outputs.0.abr.renditions.1.profile h264-360\n";
    $abrPlan = $planner->plan($loader->loadString($abrRaw, 'abr', ''), $context);
    $abrProcess = $abrPlan->processes[0];
    $abrArgv = implode(' ', $abrProcess->argv);
    check(count($abrPlan->processes) === 1, 't435 abr uses exactly one ffmpeg process', 'got ' . count($abrPlan->processes));
    check(str_contains($abrArgv, '-var_stream_map'), 't435 abr argv has var_stream_map');
    check(str_contains($abrArgv, '-master_pl_name master.m3u8'), 't435 abr writes real master.m3u8');
    check(
        str_contains($abrArgv, '/rendition_%v.m3u8')
            && str_contains($abrArgv, '/rendition_%v/seg_%06d.ts'),
        't435 abr uses %v templates for playlists and segments'
    );
    check(str_contains($abrArgv, 'v:0,a:0 v:1,a:1'), 't435 abr var_stream_map has both video+audio variants');
    check(str_contains($abrArgv, '-filter_complex') && str_contains($abrArgv, 'split=2'), 't435 abr splits one decoded video into variants');
    check(
        str_contains($abrArgv, '-b:v:0 2500k') && str_contains($abrArgv, '-b:v:1 600k')
            && str_contains($abrArgv, '-s:v:0 1280x720') && str_contains($abrArgv, '-s:v:1 640x360'),
        't435 abr per-rendition bitrate/resolution args'
    );
    check(str_contains($abrArgv, '-c:v:0 libx264') && str_contains($abrArgv, '-c:v:1 libx264'), 't435 abr per-variant encoders');
    $abrAlias = null;
    foreach ($abrProcess->prepare as $step) {
        if (($step['kind'] ?? '') === 'alias') {
            $abrAlias = $step;
        }
    }
    check($abrAlias === null, 't435 abr output has no master.m3u8 alias prepare');
    $abrHealth = null;
    foreach ($abrProcess->health as $probe) {
        if ($probe->kind === 'file-fresh') {
            $abrHealth = $probe;
        }
    }
    check(
        ($abrHealth->args['path'] ?? '') === '/tmp/tva/abr/master.m3u8',
        't435 abr file-fresh probe watches master.m3u8'
    );
    // 无音频输入时 var_stream_map 只带 v:N。
    $abrNoAudioRaw = "#type transcode\n#inputs.0.kind test\n#inputs.0.test.audio none\n"
        . "#outputs.0.type hls\n#outputs.0.path /tmp/tva/abr-noaudio\n"
        . "#outputs.0.abr.enabled true\n"
        . "#outputs.0.abr.renditions.0.profile h264-720\n"
        . "#outputs.0.abr.renditions.1.profile h264-360\n";
    $abrNoAudioArgv = implode(' ', $planner->plan($loader->loadString($abrNoAudioRaw, 'abr-noaudio', ''), $context)->processes[0]->argv);
    check(str_contains($abrNoAudioArgv, '-var_stream_map v:0 v:1'), 't435 abr video-only var_stream_map');
    check(!str_contains($abrNoAudioArgv, 'a:0'), 't435 abr video-only has no audio specifier');
    // name/bandwidth 可选字段：name 进 var_stream_map（替换 %v），bandwidth 覆盖该档视频码率。
    $abrNamedRaw = "#type transcode\n#inputs.0.url rtsp://x\n"
        . "#outputs.0.type hls\n#outputs.0.path /tmp/tva/abr-named\n"
        . "#outputs.0.abr.enabled true\n"
        . "#outputs.0.abr.renditions.0.profile h264-720\n"
        . "#outputs.0.abr.renditions.1.profile h264-360\n"
        . "#outputs.0.abr.renditions.1.name sd\n"
        . "#outputs.0.abr.renditions.1.bandwidth 700\n";
    $abrNamedArgv = implode(' ', $planner->plan($loader->loadString($abrNamedRaw, 'abr-named', ''), $context)->processes[0]->argv);
    check(str_contains($abrNamedArgv, 'name:sd') && str_contains($abrNamedArgv, '-b:v:1 700k'), 't435 abr rendition name/bandwidth');
    // 旧配置（不写 abr.enabled）保持单码率行为：没有 var_stream_map，master 别名仍在。
    check(!str_contains($autoArgv, '-var_stream_map'), 't435 single hls argv has no var_stream_map');
    $autoHealth = null;
    foreach ($autoProcess->health as $probe) {
        if ($probe->kind === 'file-fresh') {
            $autoHealth = $probe;
        }
    }
    check(
        ($autoHealth->args['path'] ?? '') === $tmp . '/media-auto/autoout/playlist.m3u8',
        't435 single hls file-fresh probe watches playlist.m3u8'
    );
    // 字段级校验：六条用户可见错误。
    $abrError = static function (string $raw, string $name) use ($planner, $loader, $context): string {
        try {
            $planner->plan($loader->loadString($raw, $name, ''), $context);
            return '';
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    };
    $abrBase = "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.path /tmp/tva/abr-err\n";
    $emptyAbr = $abrError($abrBase . "#outputs.0.abr.enabled true\n", 'abr-empty');
    check(str_contains($emptyAbr, 'outputs.0.abr.renditions 不能为空'), 't435 abr empty renditions rejected');
    $missingProfileAbr = $abrError(
        $abrBase . "#outputs.0.abr.enabled true\n#outputs.0.abr.renditions.0.profile no-such-profile\n"
            . "#outputs.0.abr.renditions.1.profile h264-360\n",
        'abr-missing'
    );
    check(
        str_contains($missingProfileAbr, 'outputs.0.abr.renditions.0.profile') && str_contains($missingProfileAbr, '编码参数不存在'),
        't435 abr missing rendition profile rejected with key'
    );
    $oneAbr = $abrError(
        $abrBase . "#outputs.0.abr.enabled true\n#outputs.0.abr.renditions.0.profile h264-720\n",
        'abr-one'
    );
    check(str_contains($oneAbr, '至少需要 2 个码率'), 't435 abr needs at least two renditions');
    $sameResAbr = $abrError(
        $abrBase . "#outputs.0.abr.enabled true\n#outputs.0.abr.renditions.0.profile h264-720\n"
            . "#outputs.0.abr.renditions.1.profile h264-720\n",
        'abr-same'
    );
    check(str_contains($sameResAbr, '分辨率不能相同'), 't435 abr duplicate resolutions rejected');
    $nonHlsAbr = $abrError(
        "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type rtmp\n#outputs.0.url rtmp://127.0.0.1/live/x\n"
            . "#outputs.0.profile h264-720\n#outputs.0.abr.enabled true\n"
            . "#outputs.0.abr.renditions.0.profile h264-720\n#outputs.0.abr.renditions.1.profile h264-360\n",
        'abr-nonhls'
    );
    check(str_contains($nonHlsAbr, '只支持 HLS 输出'), 't435 abr non-hls output rejected');
    $unknownAbr = $abrError(
        $abrBase . "#outputs.0.abr.enabled true\n#outputs.0.abr.foo bar\n"
            . "#outputs.0.abr.renditions.0.profile h264-720\n#outputs.0.abr.renditions.1.profile h264-360\n",
        'abr-unknown'
    );
    check(
        str_contains($unknownAbr, 'outputs.0.abr.foo 不是支持的字段'),
        't435 abr unknown subkey rejected'
    );
    $imageRaw = "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.name seq\n#outputs.0.type image2\n"
        . "#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/img\n";
    $imagePlan = $planner->plan($loader->loadString($imageRaw, 'img', ''), $mediaCtx);
    $imageArgv = implode(' ', $imagePlan->processes[0]->argv);
    check(str_contains($imageArgv, '-f image2') && str_contains($imageArgv, '-c:v mjpeg') && str_contains($imageArgv, '%Y%m%d%H%M%S.jpg'), 't435 image2 output');
    check(!str_contains($imageArgv, '-c:a'), 't435 image2 skips audio codec');
    // C12：图片序列不得混入视频码控参数；-c:v 恰好一次且为 mjpeg。
    $imageArgvList = $imagePlan->processes[0]->argv;
    $codecCount = 0;
    foreach ($imageArgvList as $i => $arg) {
        if ($arg === '-c:v' && (string)($imageArgvList[$i + 1] ?? '') === 'mjpeg') {
            $codecCount++;
        }
    }
    check($codecCount === 1 && !in_array('-b:v', $imageArgvList, true) && !in_array('-preset', $imageArgvList, true) && !in_array('-b:a', $imageArgvList, true), 'c12 image2 no video rate-control args');

    // C11：未支持的字段（含 options.*）必须拒绝并指出可用字段。
    $optionsRejected = '';
    try {
        $planner->plan($loader->loadString(
            "#type transcode\n#inputs.0.url rtsp://x\n#inputs.0.options.rtsp_transport udp\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/opt\n",
            'opt-bad', ''
        ), $context);
    } catch (\Throwable $e) {
        $optionsRejected = $e->getMessage();
    }
    check(str_contains($optionsRejected, 'inputs.0.options') && str_contains($optionsRejected, 'rtspTransport'), 'c11 input options rejected with migration hint');
    $unknownRejected = '';
    try {
        $planner->plan($loader->loadString(
            "#type transcode\n#inputs.0.url rtsp://x\n#inputs.0.foo bar\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/opt2\n",
            'opt-unknown', ''
        ), $context);
    } catch (\Throwable $e) {
        $unknownRejected = $e->getMessage();
    }
    check(str_contains($unknownRejected, 'inputs.0.foo 不是支持的字段'), 'c11 unknown input key rejected');
    $wizardProfiles = \Streaming\Http\View::editChannel('p', ['raw' => "#type transcode\n#inputs.0.url rtsp://x\n", 'digest' => 'd'],
        ['csrf' => 'c', 'user' => 'admin', 'online' => true, 'profiles' => [['name' => 'h264-720', 'latest' => 2]]]);
    check(str_contains($wizardProfiles, '"profiles":[{"name":"h264-720","latest":2}]'), 't435 wizard profile list');

    $offRaw = <<<'TV'
#type transcode
#lifecycle.restartInterval off
#inputs.0.url rtsp://10.0.0.21/live/off
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path /tmp/tva/off
TV;
    $offConfig = $loader->loadString($offRaw, 'off', '');
    check($offConfig->get('lifecycle.restartInterval') === 'off', 'config restartInterval off string');
    $offPlan = $planner->plan($offConfig, $context);
    check(($offPlan->processes[0]->labels['restartInterval'] ?? '') === 'off', 'plan restartInterval off');

    $multiRaw = <<<'TV'
#type transcode
#inputs.0.url rtsp://10.0.0.21/live/1
#outputs.0.name hls-high
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path /tmp/tva/multi/high
#outputs.1.name rtmp
#outputs.1.type rtmp
#outputs.1.profile h264-720
#outputs.1.url rtmp://127.0.0.1/live/multi
#outputs.2.name udp
#outputs.2.type udp
#outputs.2.profile h264-720
#outputs.2.url udp://239.1.1.1:9000
TV;
    $multi = $loader->loadString($multiRaw, 'multi', '');
    $multiPlan = $planner->plan($multi, $context);
    check(count($multiPlan->processes) === 1, 'encode-unit one process', 'got ' . count($multiPlan->processes));

    $previewRaw = <<<'TV'
#type transcode
#inputs.0.url rtsp://10.0.0.21/live/preview
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path /tmp/tva/preview-src
#preview.enabled true
TV;
    $previewConfig = $loader->loadString($previewRaw, 'preview-src', '');
    $previewPlan = $planner->plan($previewConfig, $context);
    $previewSpec = null;
    foreach ($previewPlan->processes as $spec) {
        if ($spec->role === 'preview') {
            $previewSpec = $spec;
            break;
        }
    }
    check($previewSpec !== null, 'preview process planned');
    // 预览依赖主任务的 playlist，必须声明等待点，否则主任务刚启动时预览会立即失败。
    check(
        $previewSpec !== null
        && ($previewSpec->labels['awaitPlaylist'] ?? '') === '/tmp/tva/preview-src/playlist.m3u8'
        && in_array('main', $previewSpec->dependsOn, true),
        'preview waits for playlist'
    );
    check(in_array('tee', $multiPlan->processes[0]->argv, true), 'encode-unit tee argv');
    check(count($multiPlan->processes[0]->outputs) === 3, 'encode-unit outputs');
    $multiArgv = $multiPlan->processes[0]->argv;
    $teeSpec = (string)end($multiArgv);
    check(str_contains($teeSpec, '[f=hls') && str_contains($teeSpec, '[f=flv]') && str_contains($teeSpec, '[f=mpegts]'), 'tee slave spec');
    check(($multiPlan->meta['merge_units'][0]['outputs'] ?? 0) === 3, 'encode-unit merge count');

    $perOutput = $loader->loadString(str_replace('#type transcode', "#type transcode\n#execution.mode per-output", $multiRaw), 'per', '');
    $perPlan = $planner->plan($perOutput, $context);
    check(count($perPlan->processes) === 3, 'per-output three processes');

    $mixedRaw = str_replace('#outputs.2.profile h264-720', '#outputs.2.profile h264-360', $multiRaw);
    $mixed = $loader->loadString($mixedRaw, 'mixed', '');
    $mixedPlan = $planner->plan($mixed, $context);
    check(count($mixedPlan->processes) === 2, 'different profile separate units');

    $dashRaw = <<<'TV'
#type transcode
#inputs.0.url rtsp://10.0.0.21/live/1
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path /tmp/tva/dash/hls
#outputs.1.type dash
#outputs.1.profile h264-720
#outputs.1.path /tmp/tva/dash/mpd
TV;
    $dashPlan = $planner->plan($loader->loadString($dashRaw, 'dash', ''), $context);
    check(count($dashPlan->processes) === 2, 'dash stays separate');
    $hasDashWarning = false;
    foreach ($dashPlan->warnings() as $warning) {
        if (($warning['code'] ?? '') === 'execution.dash_separate') {
            $hasDashWarning = true;
        }
    }
    check($hasDashWarning, 'dash separation warning');

    $wmParams = $tmp . '/params';
    @mkdir($wmParams . '/wm', 0700, true);
    $logo1 = $tmp . '/logo1.png';
    $logo2 = $tmp . '/logo2.png';
    file_put_contents($logo1, 'not-a-real-png');
    file_put_contents($logo2, 'not-a-real-png');
    $wmProfile = [
        'name' => 'wm',
        'version' => 1,
        'video' => ['codec' => 'libx264', 'preset' => 'veryfast', 'bitrate' => '1500k', 'resolution' => '1280x720', 'fps' => 25],
        'audio' => ['codec' => 'aac', 'bitrate' => '96k'],
        'filters' => [],
        'watermark' => [
            'enabled' => true,
            'mode' => 'rotate-random',
            'files' => [$logo1, $logo2],
            'interval' => '10s',
            'margin' => 24,
            'opacity' => 0.8,
            'scale' => '12%',
            'seed' => 7,
        ],
    ];
    file_put_contents($wmParams . '/wm/v1.json', json_encode($wmProfile, JSON_UNESCAPED_SLASHES));
    $wmContext = new RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $wmParams, 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $wmRaw = <<<'TV'
#type transcode
#inputs.0.url rtsp://10.0.0.21/live/1
#outputs.0.type hls
#outputs.0.profile wm
#outputs.0.path /tmp/tva/wm/hls
TV;
    $wmPlan = $planner->plan($loader->loadString($wmRaw, 'wm', ''), $wmContext);
    $wmArgv = $wmPlan->processes[0]->argv;
    check(in_array('-filter_complex', $wmArgv, true), 'watermark filter_complex');
    $hasOverlay = false;
    $wmFilter = '';
    foreach ($wmArgv as $arg) {
        if (is_string($arg) && str_contains($arg, 'overlay=')) {
            $hasOverlay = true;
            $wmFilter = $arg;
            break;
        }
    }
    check($hasOverlay, 'watermark overlay');
    check(str_contains($wmFilter, 'between(mod(t,20)') && str_contains($wmFilter, 'abs(sin('), 'watermark rotate-random');
    // 不再写死 [vout]：断言 -map 引用的正是 filter_complex 末尾的标签。
    $wmGraphIdx = array_search('-filter_complex', $wmArgv, true);
    $wmMapIdx = array_search('-map', $wmArgv, true);
    $wmGraphValue = $wmGraphIdx !== false ? (string)($wmArgv[$wmGraphIdx + 1] ?? '') : '';
    $wmMapValue = $wmMapIdx !== false ? (string)($wmArgv[$wmMapIdx + 1] ?? '') : '';
    preg_match('/\[([A-Za-z0-9_]+)\]$/', $wmGraphValue, $wmTail);
    check(
        in_array('-loop', $wmArgv, true)
        && ($wmTail[1] ?? '') !== ''
        && $wmMapValue === '[' . $wmTail[1] . ']',
        'watermark inputs/map label match'
    );

    // T4-40：编码器目录友好名与三态。
    $caps = new \Streaming\Kernel\CapabilityIndex(
        encoders: ['libx264' => true, 'aac' => true, 'h264_nvenc' => true],
        filters: ['overlay' => true, 'drawtext' => true, 'scale' => true, 'colorchannelmixer' => true],
        protocols: ['rtsp' => true],
        muxers: ['hls' => true],
        demuxers: ['rtsp' => true],
        version: 'test',
        available: true,
    );
    $vendorState = [];
    $devices = ['dri' => true, 'nvidia' => true, 'amd' => false, 'intel' => false, 'vaapi' => true, 'apple' => false];
    foreach (\Streaming\Kernel\EncoderCatalog::vendors($caps, $devices) as $row) {
        $vendorState[$row['value']] = $row['state'];
    }
    check(($vendorState['nvidia'] ?? '') === 'detected' && ($vendorState['intel-qsv'] ?? '') === 'absent', 't440 vendor three states');
    check(($vendorState['cpu'] ?? '') === 'verified', 't440 cpu verified');
    check(\Streaming\Kernel\EncoderCatalog::vendorLabel('nvidia') === 'NVIDIA (NVENC)', 't440 vendor friendly name');
    check(\Streaming\Kernel\EncoderCatalog::vendorLabel('qsv') === 'Intel (QSV)', 't440 legacy vendor alias');
    // T4-49：编码器清单里有名字但机器没有设备时，厂商必须不可选（absent），不能是 detected。
    $noDevices = ['dri' => false, 'nvidia' => false, 'amd' => false, 'intel' => false, 'vaapi' => false, 'apple' => false];
    $bareVendors = [];
    foreach (\Streaming\Kernel\EncoderCatalog::vendors($caps, $noDevices) as $row) {
        $bareVendors[$row['value']] = $row;
    }
    check(
        ($bareVendors['nvidia']['state'] ?? '') === 'absent'
            && ($bareVendors['nvidia']['encoders'] ?? 0) === 1
            && str_contains((string)($bareVendors['nvidia']['reason'] ?? ''), 'GPU 设备'),
        't449 nvidia without device is absent'
    );
    check(($bareVendors['cpu']['state'] ?? '') === 'verified', 't449 cpu unaffected by device probe');
    $bareEncoders = [];
    foreach (\Streaming\Kernel\EncoderCatalog::videoEncoders($caps, $noDevices) as $row) {
        $bareEncoders[$row['value']] = $row['state'];
    }
    check(($bareEncoders['h264_nvenc'] ?? '') === 'absent' && ($bareEncoders['libx264'] ?? '') === 'verified', 't449 encoders without device are absent');
    $encoderState = [];
    foreach (\Streaming\Kernel\EncoderCatalog::videoEncoders($caps, $devices) as $row) {
        $encoderState[$row['value']] = $row['state'];
    }
    check(($encoderState['libx264'] ?? '') === 'verified' && ($encoderState['h264_nvenc'] ?? '') === 'detected' && ($encoderState['h264_qsv'] ?? '') === 'absent', 't440 encoder three states');
    check(\Streaming\Kernel\EncoderCatalog::presetValid('libx264', 'veryfast') === true, 't440 x264 preset accepted');
    check(\Streaming\Kernel\EncoderCatalog::presetValid('libx264', 'p4') === false, 't440 x264 rejects nvenc preset');
    check(\Streaming\Kernel\EncoderCatalog::presetValid('h264_nvenc', 'p4') === true, 't440 nvenc preset accepted');

    // T4-40：详细编码参数写入 argv（码控/profile/level/GOP/tune/x264 参数/音频布局与响度）。
    @mkdir($wmParams . '/detail', 0700, true);
    file_put_contents($wmParams . '/detail/v1.json', json_encode([
        'video' => [
            'codec' => 'libx264', 'preset' => 'veryfast', 'profile' => 'high', 'level' => '4.1',
            'tune' => 'zerolatency', 'gop' => 100, 'rateControl' => 'vbr', 'bitrate' => '2000k',
            'maxBitrate' => '2500k', 'bufSize' => '5000k', 'x264Params' => 'ref=4:bframes=3',
            'resolution' => '1920x1080', 'fps' => 30, 'pixFmt' => 'yuv420p',
        ],
        'audio' => ['codec' => 'aac', 'bitrate' => '128k', 'samplerate' => '48000', 'channels' => '2', 'layout' => 'stereo', 'loudness' => '-16'],
    ], JSON_UNESCAPED_SLASHES));
    $detailRaw = "#type transcode\n#inputs.0.url rtsp://10.0.0.31/live/1\n#outputs.0.type hls\n#outputs.0.profile detail\n#outputs.0.path /tmp/tva/detail/hls\n";
    $detailArgv = $planner->plan($loader->loadString($detailRaw, 'detail', ''), $wmContext)->processes[0]->argv;
    $detailText = implode(' ', $detailArgv);
    check(str_contains($detailText, '-profile:v high') && str_contains($detailText, '-level:v 4.1'), 't440 profile/level args');
    check(str_contains($detailText, '-tune zerolatency') && str_contains($detailText, '-x264-params ref=4:bframes=3'), 't440 tune/x264 args');
    check(str_contains($detailText, '-g 100') && str_contains($detailText, '-maxrate 2500k') && str_contains($detailText, '-bufsize 5000k'), 't440 gop/vbr args');
    check(str_contains($detailText, '-pix_fmt yuv420p'), 't440 pix fmt arg');
    check(str_contains($detailText, 'aformat=channel_layouts=stereo') && str_contains($detailText, 'loudnorm=I=-16'), 't440 audio layout/loudness');

    // 带能力清单时，非法 preset 在保存/计划阶段直接报错。
    $guiContext = new RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $wmParams, 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: $caps,
    );
    @mkdir($wmParams . '/badpreset', 0700, true);
    file_put_contents($wmParams . '/badpreset/v1.json', json_encode([
        'video' => ['codec' => 'libx264', 'preset' => 'nonsense'],
    ], JSON_UNESCAPED_SLASHES));
    $badPreset = '';
    try {
        $planner->plan($loader->loadString("#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.profile badpreset\n#outputs.0.path /tmp/tva/bad\n", 'badpreset', ''), $guiContext);
    } catch (\Throwable $e) {
        $badPreset = $e->getMessage();
    }
    check(str_contains($badPreset, 'preset 只能是'), 't440 invalid preset rejected');

    // T4-41：图片 + 文字水印混排。
    $fontFile = $tmp . '/wm-font.ttf';
    file_put_contents($fontFile, 'fake-font');
    @mkdir($wmParams . '/mixed-wm', 0700, true);
    file_put_contents($wmParams . '/mixed-wm/v1.json', json_encode([
        'video' => ['codec' => 'libx264', 'preset' => 'veryfast', 'bitrate' => '1000k', 'resolution' => '1280x720', 'fps' => 25],
        'audio' => ['codec' => 'aac', 'bitrate' => '64k'],
        'watermark' => ['enabled' => true, 'items' => [
            ['type' => 'image', 'files' => [$logo1], 'mode' => 'rotate-random', 'interval' => '5s', 'margin' => 16, 'opacity' => 0.7, 'scale' => '10%', 'seed' => 3, 'position' => 'top-left'],
            ['type' => 'text', 'text' => 'Live: %{pts\\:hms}', 'fontFile' => $fontFile, 'fontSize' => 30, 'fontColor' => 'yellow', 'box' => true, 'boxColor' => 'black@0.4', 'opacity' => 0.9, 'position' => 'bottom-right', 'lineSpacing' => 6, 'enable' => 'between(t,0,60)'],
        ]],
    ], JSON_UNESCAPED_SLASHES));
    $mixedWmRaw = "#type transcode\n#inputs.0.url rtsp://10.0.0.31/live/1\n#outputs.0.type hls\n#outputs.0.profile mixed-wm\n#outputs.0.path /tmp/tva/mixedwm\n";
    $mixedWmPlan = $planner->plan($loader->loadString($mixedWmRaw, 'mixedwm', ''), $wmContext);
    $mixedFilter = '';
    foreach ($mixedWmPlan->processes[0]->argv as $arg) {
        if (is_string($arg) && str_contains($arg, 'drawtext=')) {
            $mixedFilter = $arg;
        }
    }
    check(str_contains($mixedFilter, 'drawtext=') && str_contains($mixedFilter, "text='Live\\: %{pts\\:hms}'"), 't441 mixed watermark drawtext + escaping');
    check(str_contains($mixedFilter, 'fontfile=') && str_contains($mixedFilter, 'wm-font.ttf') && str_contains($mixedFilter, 'fontsize=30'), 't441 text watermark font args');
    check(str_contains($mixedFilter, "enable='between(t,0,60)'") && str_contains($mixedFilter, 'box=1'), 't441 text window/box');
    $mixedGraph = '';
    foreach ($mixedWmPlan->processes[0]->argv as $arg) {
        if (is_string($arg) && str_contains($arg, 'overlay=')) {
            $mixedGraph = $arg;
        }
    }
    check(str_contains($mixedGraph, 'overlay=') && str_contains($mixedGraph, 'drawtext='), 't441 image and text stack in one graph');
    check(str_contains($mixedGraph, '[vout]'), 't441 graph ends with vout label');

    // 图最终标签必须与 -map 引用一致（C16）：纯文字、图片+文字两种都要成立。
    @mkdir($wmParams . '/textonly', 0700, true);
    file_put_contents($wmParams . '/textonly/v1.json', json_encode([
        'video' => ['codec' => 'libx264', 'bitrate' => '500k'],
        'watermark' => ['enabled' => true, 'items' => [
            ['type' => 'text', 'text' => 'ONLY', 'fontFile' => $fontFile],
        ]],
    ], JSON_UNESCAPED_SLASHES));
    $textOnlyPlan = $planner->plan($loader->loadString(
        "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.profile textonly\n#outputs.0.path /tmp/tva/textonly\n",
        'textonly', ''
    ), $wmContext);
    $labelMatches = static function (array $argv): bool {
        $graphIdx = array_search('-filter_complex', $argv, true);
        $mapIdx = array_search('-map', $argv, true);
        if ($graphIdx === false || $mapIdx === false) {
            return false;
        }
        $graph = (string)($argv[$graphIdx + 1] ?? '');
        $mapValue = (string)($argv[$mapIdx + 1] ?? '');
        if (preg_match('/\[([A-Za-z0-9_]+)\]$/', $graph, $m) !== 1) {
            return false;
        }
        return $mapValue === '[' . $m[1] . ']';
    };
    check(
        $labelMatches($textOnlyPlan->processes[0]->argv) && $labelMatches($mixedWmPlan->processes[0]->argv),
        't441 graph final label matches -map (text-only and mixed)'
    );

    // 缺字体 / 时间窗非法 → plan 报错，不静默跳过。
    @mkdir($wmParams . '/badfont', 0700, true);
    file_put_contents($wmParams . '/badfont/v1.json', json_encode([
        'video' => ['codec' => 'libx264', 'bitrate' => '500k'],
        'watermark' => ['enabled' => true, 'items' => [['type' => 'text', 'text' => 'x', 'fontFile' => $tmp . '/no-font.ttf']]],
    ], JSON_UNESCAPED_SLASHES));
    $badFont = '';
    try {
        $planner->plan($loader->loadString("#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.profile badfont\n#outputs.0.path /tmp/tva/badfont\n", 'badfont', ''), $wmContext);
    } catch (\Throwable $e) {
        $badFont = $e->getMessage();
    }
    check(str_contains($badFont, '字体文件不存在'), 't441 missing font fatal');

    @mkdir($wmParams . '/badenable', 0700, true);
    file_put_contents($wmParams . '/badenable/v1.json', json_encode([
        'video' => ['codec' => 'libx264', 'bitrate' => '500k'],
        'watermark' => ['enabled' => true, 'items' => [['type' => 'text', 'text' => 'x', 'fontFile' => $fontFile, 'enable' => 'from 0 to 10']]],
    ], JSON_UNESCAPED_SLASHES));
    $badEnable = '';
    try {
        $planner->plan($loader->loadString("#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.profile badenable\n#outputs.0.path /tmp/tva/badenable\n", 'badenable', ''), $wmContext);
    } catch (\Throwable $e) {
        $badEnable = $e->getMessage();
    }
    check(str_contains($badEnable, 'enable 需要形如'), 't441 invalid text window rejected');

    // C14：tvlist 水印字段必须 422 + 迁移提示，不能静默忽略。
    $tvWatermark = '';
    try {
        $planner->plan($loader->loadString(
            "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/tvwm\n#outputs.0.watermark.files.0 logo.png\n",
            'tvwm', ''
        ), $context);
    } catch (\Throwable $e) {
        $tvWatermark = $e->getMessage();
    }
    check(str_contains($tvWatermark, 'outputs.0.watermark') && str_contains($tvWatermark, '迁移到编码参数'), 't441 tvlist watermark rejected with migration hint');
    check(!str_contains($tvWatermark, '至少需要一个输出'), 't441 watermark rejection has no generic output error');
    $tvOverlay = '';
    try {
        $planner->plan($loader->loadString(
            "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/tvwm2\n#outputs.0.overlay.watermark.enabled true\n",
            'tvwm2', ''
        ), $context);
    } catch (\Throwable $e) {
        $tvOverlay = $e->getMessage();
    }
    check(str_contains($tvOverlay, 'outputs.0.overlay.watermark'), 't441 tvlist overlay watermark rejected');

    // T4-41 集成：真实跑一次带文字水印的频道，必须产出切片。
    // 单测只验 argv 含 drawtext，曾漏过「filter 输出标签与 -map 不一致」这类只有真跑才暴露的问题。
    if (DIRECTORY_SEPARATOR === '/' && is_executable('/usr/bin/ffmpeg')) {
        $realFont = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
        @mkdir($wmParams . '/wmreal', 0700, true);
        file_put_contents($wmParams . '/wmreal/v1.json', json_encode([
            'video' => ['codec' => 'libx264', 'preset' => 'ultrafast', 'bitrate' => '300k', 'resolution' => '320x180', 'fps' => 10],
            'watermark' => ['enabled' => true, 'items' => [
                ['type' => 'text', 'text' => 'LIVE', 'fontFile' => $realFont, 'fontSize' => 24, 'fontColor' => 'white'],
            ]],
        ], JSON_UNESCAPED_SLASHES));
        $realCtx = new RuntimeContext(
            root: $root,
            paths: ['config' => $root . '/config', 'encoding_params' => $wmParams, 'tvlist' => $root . '/config/tvlist'],
            ffmpeg: '/usr/bin/ffmpeg',
            ffprobe: '/usr/bin/ffprobe',
            capabilities: null,
        );
        $wmRealRaw = "#type transcode\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
            . "#outputs.0.type hls\n#outputs.0.profile wmreal\n#outputs.0.path {$tmp}/wmreal-out\n#outputs.0.segment 1\n";
        @mkdir($tmp . '/wmreal-out', 0700, true);
        $wmRealConfig = $loader->loadString($wmRealRaw, 'wmreal', '');
        $wmRealPlan = $planner->plan($wmRealConfig, $realCtx);
        // 走 Supervisor 真实启动（而不是只跑 argv），覆盖“频道起不来”的完整链路。
        $wmRealStore = StateStore::open($tmp . '/wmreal.sqlite');
        $wmRealStore->upsertChannel('wmreal', 'transcode', 'digest', true);
        $wmRealStore->setDesiredState('wmreal', 'on');
        $wmRealSupervisor = new Supervisor($wmRealStore, new ProcessBackend($tmp . '/wmreal-logs', $tmp . '/wmreal-media'));
        $wmRealBudget = 1;
        $wmRealSupervisor->reconcileChannel($wmRealStore->getChannel('wmreal'), $wmRealConfig, $wmRealPlan, $wmRealBudget);
        sleep(6);
        $wmRealTask = $wmRealStore->getTask('wmreal:main');
        $wmRealSegs = glob($tmp . '/wmreal-out/*.ts') ?: [];
        check(
            $wmRealTask !== null
            && ($wmRealTask['state'] ?? '') === 'RUNNING'
            && count($wmRealSegs) >= 1,
            't441 watermark channel really produces segments'
        );
        $wmRealSupervisor->stopChannel('wmreal');
    } else {
        check(true, 't441 watermark channel really produces segments (linux only)');
    }

    // T4-39：运行期钩子归一化与安全校验。
    $hooksDir = $tmp . '/hooks';
    @mkdir($hooksDir, 0700, true);
    file_put_contents($hooksDir . '/ok.sh', "#!/bin/sh\necho hook-ok\n");
    @chmod($hooksDir . '/ok.sh', 0750);
    $hookRunner = new \Streaming\Kernel\HookRunner(null, $hooksDir);
    $hookErrors = [];
    $hookList = $hookRunner->normalize([
        ['phase' => 'pre_start', 'script' => 'ok.sh', 'args' => ['a', 'b'], 'timeout' => '5s', 'fatal' => true],
    ], $hookErrors);
    check(count($hookList) === 1 && $hookList[0]['timeout'] === 5 && $hookList[0]['fatal'] === true && $hookErrors === [], 't439 hook normalize');
    $hookErrors = [];
    $hookBad = $hookRunner->normalize([['phase' => 'pre_start', 'script' => '../escape.sh']], $hookErrors);
    check($hookBad === [] && $hookErrors !== [], 't439 hook path traversal rejected');
    $hookErrors = [];
    $hookBad = $hookRunner->normalize([['phase' => 'nope', 'script' => 'ok.sh']], $hookErrors);
    check($hookBad === [] && $hookErrors !== [], 't439 hook phase rejected');
    $hookErrors = [];
    $hookBad = $hookRunner->normalize([['phase' => 'pre_start', 'script' => 'ok.sh', 'args' => [str_repeat('a', 600)]]], $hookErrors);
    check($hookBad === [] && $hookErrors !== [], 't439 hook long arg rejected');
    $hookErrors = [];
    $hookBad = $hookRunner->normalize([['phase' => 'pre_start', 'script' => 'missing.sh']], $hookErrors);
    check($hookBad === [] && $hookErrors !== [], 't439 hook missing script rejected');

    // 计划阶段带 hooks：进入 meta，越界脚本直接报错。
    $hookCtx = new RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist', 'hooks' => $hooksDir],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $hookRaw = "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/hooks\n#hooks.0.phase pre_start\n#hooks.0.script ok.sh\n#hooks.0.timeout 3s\n";
    $hookPlan = $planner->plan($loader->loadString($hookRaw, 'hook-ch', ''), $hookCtx);
    check(($hookPlan->meta['hooks'][0]['timeout'] ?? 0) === 3, 't439 hooks in plan meta');
    $hookEscape = '';
    try {
        $planner->plan($loader->loadString(str_replace('ok.sh', '../x.sh', $hookRaw), 'hook-ch2', ''), $hookCtx);
    } catch (\Throwable $e) {
        $hookEscape = $e->getMessage();
    }
    check(str_contains($hookEscape, '不在允许目录内'), 't439 out-of-dir hook rejected at plan');

    // Linux 上执行钩子：成功、非零退出 fatal、超时终止。
    if (DIRECTORY_SEPARATOR === '/') {
        $hookStore = StateStore::open($tmp . '/hooks.sqlite');
        file_put_contents($hooksDir . '/fail.sh', "#!/bin/sh\necho boom >&2\nexit 3\n");
        @chmod($hooksDir . '/fail.sh', 0750);
        file_put_contents($hooksDir . '/slow.sh', "#!/bin/sh\nsleep 5\n");
        @chmod($hooksDir . '/slow.sh', 0750);
        $execRunner = new \Streaming\Kernel\HookRunner($hookStore, $hooksDir);
        $okRun = $execRunner->run([['phase' => 'pre_start', 'script' => $hooksDir . '/ok.sh', 'args' => [], 'timeout' => 5, 'fatal' => true]], 'pre_start', 'hook-ch');
        check($okRun['ok'] === true && str_contains($okRun['results'][0]['output'] ?? '', 'hook-ok'), 't439 hook executes');
        $failRun = $execRunner->run([['phase' => 'pre_start', 'script' => $hooksDir . '/fail.sh', 'args' => [], 'timeout' => 5, 'fatal' => true]], 'pre_start', 'hook-ch');
        check($failRun['ok'] === false && ($failRun['failed']['exit_code'] ?? null) === 3, 't439 fatal hook blocks');
        $start = microtime(true);
        $slowRun = $execRunner->run([['phase' => 'pre_start', 'script' => $hooksDir . '/slow.sh', 'args' => [], 'timeout' => 1, 'fatal' => true]], 'pre_start', 'hook-ch');
        check($slowRun['ok'] === false && ($slowRun['failed']['timed_out'] ?? false) === true && microtime(true) - $start < 10, 't439 hook timeout killed');
    } else {
        check(true, 't439 hook executes (linux only)');
        check(true, 't439 fatal hook blocks (linux only)');
        check(true, 't439 hook timeout killed (linux only)');
    }

    // T4-61（C17）：fatal 钩子失败后退避，不在每个 tick 重复写事件/快照。
    if (DIRECTORY_SEPARATOR === '/') {
        $c17Store = StateStore::open($tmp . '/c17.sqlite');
        file_put_contents($hooksDir . '/fatal17.sh', "#!/bin/sh\nexit 9\n");
        @chmod($hooksDir . '/fatal17.sh', 0750);
        $c17Supervisor = new Supervisor(
            $c17Store,
            new ProcessBackend($tmp . '/c17logs', $tmp . '/c17media'),
            new \Streaming\Kernel\HookRunner($c17Store, $hooksDir),
        );
        $c17Raw = "#type transcode\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
            . "#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/c17out\n"
            . "#hooks.0.phase pre_start\n#hooks.0.script fatal17.sh\n#hooks.0.fatal true\n";
        $c17Config = $loader->loadString($c17Raw, 'c17', '');
        $c17Plan = $planner->plan($c17Config, $hookCtx);
        $c17Store->upsertChannel('c17', 'transcode', $c17Config->digest, true);
        $c17Store->setDesiredState('c17', 'on');
        $c17Channel = $c17Store->getChannel('c17');
        $c17Budget = 3;
        $r1 = $c17Supervisor->reconcileChannel($c17Channel, $c17Config, $c17Plan, $c17Budget);
        $taskRow = $c17Store->getTask('c17:main');
        $blocked1 = (int)$c17Store->pdo()->query("SELECT COUNT(*) FROM task_events WHERE kind='task.start_blocked'")->fetchColumn();
        check(($r1['status'] ?? '') === 'BACKOFF' && (int)($taskRow['attempts'] ?? 0) === 1 && (int)($taskRow['next_attempt_at'] ?? 0) > time(), 'c17 fatal hook backs off with delay');
        $c17Budget = 3;
        $r2 = $c17Supervisor->reconcileChannel($c17Channel, $c17Config, $c17Plan, $c17Budget);
        $blocked2 = (int)$c17Store->pdo()->query("SELECT COUNT(*) FROM task_events WHERE kind='task.start_blocked'")->fetchColumn();
        check(($r2['status'] ?? '') === 'BACKOFF' && $blocked2 === $blocked1, 'c17 backoff does not repeat events');
        $c17Store->updateTask('c17:main', ['next_attempt_at' => 0]);
        $c17Budget = 3;
        $r3 = $c17Supervisor->reconcileChannel($c17Channel, $c17Config, $c17Plan, $c17Budget);
        $task3 = $c17Store->getTask('c17:main');
        check(($r3['status'] ?? '') === 'BACKOFF' && (int)($task3['attempts'] ?? 0) === 2, 'c17 retry after backoff increments attempts');
    } else {
        check(true, 'c17 fatal hook backs off with delay (linux only)');
        check(true, 'c17 backoff does not repeat events (linux only)');
        check(true, 'c17 retry after backoff increments attempts (linux only)');
    }

    // T4-38：PID/流选择映射为 -map 0:<index>。
    $pidRaw = "#type transcode\n#inputs.0.url udp://@239.1.1.1:5000\n"
        . "#inputs.0.streams.0.pid 256\n#inputs.0.streams.0.index 1\n#inputs.0.streams.0.type video\n"
        . "#inputs.0.streams.1.pid 257\n#inputs.0.streams.1.index 2\n#inputs.0.streams.1.type audio\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/tva/pid\n";
    $pidPlan = $planner->plan($loader->loadString($pidRaw, 'pid-ch', ''), $context);
    $pidArgv = $pidPlan->processes[0]->argv;
    $mapValues = [];
    foreach ($pidArgv as $i => $arg) {
        if ($arg === '-map') {
            $mapValues[] = (string)($pidArgv[$i + 1] ?? '');
        }
    }
    check(in_array('0:1', $mapValues, true) && in_array('0:2', $mapValues, true), 't438 pid selection maps stream indexes');
    $pidMissing = '';
    try {
        $planner->plan($loader->loadString(str_replace('#inputs.0.streams.0.index 1', '', $pidRaw), 'pid-ch2', ''), $context);
    } catch (\Throwable $e) {
        $pidMissing = $e->getMessage();
    }
    check(str_contains($pidMissing, 'index 缺失'), 't438 missing stream index rejected');

    // T4-38：StreamTools 解析/抓包/草稿（注入执行器，避免依赖真实工具）。
    $toolCalls = [];
    $toolExec = static function (array $argv, int $timeout) use (&$toolCalls): array {
        $toolCalls[] = $argv;
        $name = basename((string)$argv[0]);
        $writeIndex = array_search('-w', $argv, true);
        if ($writeIndex !== false) {
            file_put_contents((string)$argv[$writeIndex + 1], str_repeat("\x47", 188 * 4));
            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        }
        if ($name === 'tshark') {
            return ['code' => 0, 'stdout' => "10.0.0.1\t5000\t239.1.1.1\t5000\n10.0.0.1\t5000\t239.1.1.1\t5000\n10.0.0.2\t6000\t239.1.1.2\t6000\n", 'stderr' => '', 'timed_out' => false];
        }
        $payload = [
            'programs' => [['program_id' => 1, 'pmt_pid' => 4096, 'tags' => ['service_name' => 'CCTV-1', 'service_provider' => 'TVA']]],
            'streams' => [
                ['index' => 0, 'id' => '256', 'codec_type' => 'video', 'codec_name' => 'h264'],
                ['index' => 1, 'id' => '257', 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'chi']],
            ],
            'format' => ['format_name' => 'mpegts'],
        ];
        return ['code' => 0, 'stdout' => json_encode($payload), 'stderr' => '', 'timed_out' => false];
    };
    $toolsDir = $tmp . '/tools';
    @mkdir($toolsDir, 0700, true);
    $streamTools = new \Streaming\Kernel\StreamTools('/usr/bin/ffprobe', '/usr/bin/tcpdump', '/usr/bin/tshark', $toolsDir, $toolExec);
    $probe = $streamTools->probeStream('udp://@239.1.1.1:5000');
    check(($probe['programs'][0]['service_name'] ?? '') === 'CCTV-1' && count($probe['streams']) === 2, 't438 probe stream parses programs');
    check(($probe['streams'][0]['pid'] ?? 0) === 256 && ($probe['streams'][1]['index'] ?? -1) === 1, 't438 probe stream pid/index');
    check(str_contains((string)$probe['draft'], '#inputs.0.streams.0.pid 256') && str_contains((string)$probe['draft'], '#inputs.0.streams.0.index 0'), 't438 draft contains pid/index');
    check(($probe['suggested_name'] ?? '') === 'cctv-1', 't438 suggested name from service_name');
    $capture = $streamTools->captureUdp('eth0', 5);
    check(count($capture['sessions']) === 2 && ($capture['sessions'][0]['packets'] ?? 0) === 2, 't438 capture lists sessions');
    check(str_starts_with((string)$capture['sessions'][0]['url'], 'udp://@239.1.1.1:5000'), 't438 multicast url');
    check(($capture['tshark'] ?? false) === true && ($capture['draft'] ?? '') !== '', 't438 capture draft');
    $degradedTools = new \Streaming\Kernel\StreamTools('/usr/bin/ffprobe', '/usr/bin/tcpdump', '', $toolsDir, $toolExec);
    $degraded = $degradedTools->captureUdp('eth0', 5);
    check(($degraded['tshark'] ?? true) === false && str_contains((string)$degraded['note'], 'tshark'), 't438 missing tshark degrades with note');

    // T4-48：系统工具路径与检测（五项工具的状态、版本、缺失提示）。
    $toolVersionExec = static function (array $argv, int $timeout): array {
        $versions = [
            'ffmpeg' => 'ffmpeg version 8.0-test',
            'ffprobe' => 'ffprobe version 8.0-test',
            'tcpdump' => 'tcpdump version 4.99-test',
            'tshark' => 'TShark (Wireshark) 4.2-test',
            'ip' => 'ip utility, iproute2-6.1-test',
        ];
        $name = basename((string)($argv[0] ?? ''));
        return ['code' => 0, 'stdout' => (($versions[$name] ?? '') . "\n"), 'stderr' => '', 'timed_out' => false];
    };
    $toolInfo = (new \Streaming\Kernel\StreamTools('/usr/bin/ffprobe', '/usr/bin/tcpdump', '/usr/bin/tshark', $toolsDir, $toolVersionExec, '/usr/bin/ffmpeg', '/usr/bin/ip'))->describe();
    check(count($toolInfo) === 5, 't448 five system tools listed');
    check(array_column($toolInfo, 'key') === ['ffmpeg', 'ffprobe', 'tcpdump', 'tshark', 'ip'], 't448 tool order');
    check(($toolInfo[0]['available'] ?? false) === true && str_contains((string)$toolInfo[0]['version'], 'ffmpeg version'), 't448 ffmpeg version detected');
    check(($toolInfo[4]['available'] ?? false) === true && str_contains((string)$toolInfo[4]['version'], 'ip utility'), 't448 ip version detected');
    $missingTools = (new \Streaming\Kernel\StreamTools('/usr/bin/ffprobe', '', '', $toolsDir, $toolVersionExec, '/usr/bin/ffmpeg', ''))->describe();
    check(($missingTools[3]['available'] ?? true) === false && ($missingTools[3]['note'] ?? '') === '未配置路径', 't448 missing tool reported');

    @mkdir($tmp . '/toolcfg', 0700, true);
    file_put_contents($tmp . '/toolcfg/tools.json', (string)json_encode(['tools' => ['ffmpeg' => '/opt/x/ffmpeg', 'tcpdump' => '/opt/x/tcpdump', 'tshark' => '']]));
    $mergedTools = \Streaming\Kernel\App::mergeToolOverrides(
        ['ffmpeg' => '/usr/bin/ffmpeg', 'ffprobe' => '/usr/bin/ffprobe', 'tools' => ['tcpdump' => '/usr/bin/tcpdump']],
        $tmp . '/toolcfg'
    );
    check(($mergedTools['ffmpeg'] ?? '') === '/opt/x/ffmpeg' && ($mergedTools['tools']['tcpdump'] ?? '') === '/opt/x/tcpdump', 't448 tools.json override');
    check(($mergedTools['ffprobe'] ?? '') === '/usr/bin/ffprobe', 't448 unspecified tool keeps default');
    $envToolBefore = getenv('TVA_FFMPEG');
    putenv('TVA_FFMPEG=/env/ffmpeg');
    $mergedEnv = \Streaming\Kernel\App::mergeToolOverrides(['ffmpeg' => '/usr/bin/ffmpeg'], $tmp . '/toolcfg');
    putenv($envToolBefore === false ? 'TVA_FFMPEG' : 'TVA_FFMPEG=' . $envToolBefore);
    check(($mergedEnv['ffmpeg'] ?? '') === '/usr/bin/ffmpeg', 't448 env wins over tools.json');

    // T4-19：孤儿进程检测（伪 /proc）与诊断包（脱敏）。
    $procRoot = $tmp . '/proc';
    foreach ([4001, 4002, 4003, 4004, 4005] as $pidDir) {
        @mkdir($procRoot . '/' . $pidDir, 0700, true);
    }
    $orphanPrefix = $tmp . '/orphanprefix';
    @mkdir($orphanPrefix, 0700, true);
    file_put_contents($procRoot . '/4001/cmdline', $orphanPrefix . "/bin/transcoderd\0--skip-preflight\0");
    file_put_contents($procRoot . '/4002/cmdline', "/usr/bin/ffmpeg\0-i\0" . $orphanPrefix . "/var/media/demo/playlist.m3u8\0");
    file_put_contents($procRoot . '/4003/cmdline', $orphanPrefix . "/bin/transcoderd\0");
    file_put_contents($procRoot . '/4004/cmdline', "/usr/bin/php\0-S\0127.0.0.1:1\0--root\0" . $orphanPrefix . "/public\0");
    // R3：finalize 辅助进程命令行带 media 路径，但不是转码子进程，不得被当孤儿。
    file_put_contents(
        $procRoot . '/4005/cmdline',
        "/usr/bin/frankenphp\0php-cli\0" . $orphanPrefix . "/bin/tva-publish-finalize\0"
            . '{"id":"settings","entries":[{"target":"' . $orphanPrefix . '/var/media/pubroot-disk/croot"}]}' . "\0"
    );
    $orphanList = \Streaming\Kernel\OrphanScanner::scan($orphanPrefix, [4002], 4003, $procRoot);
    check(count($orphanList) === 1 && $orphanList[0]['pid'] === 4001, 't419 orphan scan finds untracked process');
    check(
        !in_array(4005, array_column($orphanList, 'pid'), true),
        'r3 orphan scan excludes tva-publish-finalize control helper'
    );

    $bundleLogs = ['transcoderd.log' => "start\nrtsp://user:pass@10.0.0.1/live token=secret123\n"];
    $bundlePath = \Streaming\Kernel\DiagnosticsBundle::build(
        ['version' => '0.0-test', 'edition' => 'community', 'ffmpeg' => '/usr/bin/ffmpeg', 'ffprobe' => '', 'socket' => '', 'capabilities' => [], 'state' => ['integrity' => 'ok'], 'tools' => [], 'extension_lines' => []],
        $orphanList,
        $bundleLogs
    );
    check(is_file($bundlePath) && filesize($bundlePath) > 0, 't419 diagnostics bundle built');
    $bundleZip = new ZipArchive();
    $bundleZip->open($bundlePath);
    $bundleSummary = (string)$bundleZip->getFromName('summary.json');
    $bundleDoctor = (string)$bundleZip->getFromName('doctor.txt');
    $bundleLog = (string)$bundleZip->getFromName('logs/transcoderd.log');
    $bundleZip->close();
    @unlink($bundlePath);
    check(str_contains($bundleSummary, '"orphan_processes"') && str_contains($bundleSummary, '"version": "0.0-test"'), 't419 bundle summary');
    check(str_contains($bundleDoctor, 'ffmpeg: /usr/bin/ffmpeg'), 't419 bundle doctor');
    check(str_contains($bundleLog, 'rtsp://***:***@') && !str_contains($bundleLog, 'user:pass') && !str_contains($bundleLog, 'secret123'), 't419 bundle log redacted');

    $profiles = new ProfileRegistry($root . '/config/encoding-params');
    $profile = $profiles->resolve('h264-720');
    check($profile['version'] === 1 && $profile['reference'] === 'h264-720@1', 'profile resolve');
    $pinned = $profiles->resolve('h264-720@1');
    check($pinned['version'] === 1, 'profile pinned version');

    $preflightResults = (new PreflightRunner())->run($plan, $context, true);
    check(count($preflightResults) >= 4, 'preflight results');

    $db = $tmp . '/state.sqlite';
    $store = StateStore::open($db);
    $leaseA = $store->leaseAcquire('owner-a', 5);
    check($leaseA !== null && $leaseA['token'] === 1, 'lease acquire');
    check($store->leaseAcquire('owner-b', 5) === null, 'lease contention');
    check($store->leaseRenew('owner-a', 1, 5), 'lease renew');
    $store->leaseRelease('owner-a', 1);
    $leaseB = $store->leaseAcquire('owner-b', 5);
    check($leaseB !== null && $leaseB['token'] === 2, 'lease fencing token');

    // 同主机 + 原 pid 已退出（崩溃/强杀）时允许立即接管，不必等 TTL（仅 Linux 用 /proc 判断）
    if (DIRECTORY_SEPARATOR === '/') {
        $leasePeek = new PDO('sqlite:' . $db);
        $deadOwner = gethostname() . ':999999';
        $deadExpires = time() + 30;
        $leasePeek->exec("UPDATE supervisor_lease SET owner = '" . $deadOwner . "', pid = 999999, expires_at = " . $deadExpires . ' WHERE id = 1');
        $takeoverOwner = gethostname() . ':' . getmypid();
        $takeover = $store->leaseAcquire($takeoverOwner, 5);
        check($takeover !== null && $takeover['token'] === 3, 'lease takeover from dead pid');
        $store->leaseRelease($takeoverOwner, $takeover['token'] ?? 0);
    }

    $store->upsertChannel('test', 'transcode', 'digest', true);
    $store->setDesiredState('test', 'on');
    $stored = $store->getChannel('test');
    check($stored !== null && $stored['desired_state'] === 'on', 'channel desired');

    $backend = new ProcessBackend($tmp . '/logs', $tmp . '/media');
    $supervisor = new Supervisor($store, $backend);
    $config = new ChannelConfig('test', 'transcode', '', '', [], 'digest');
    $spec = new ProcessSpec(
        role: 'main',
        binary: PHP_BINARY,
        argv: [PHP_BINARY, '-r', 'sleep(30);'],
        health: [],
        labels: ['restartInterval' => 'off', 'restartJitter' => '0s'],
    );
    $testPlan = new TaskPlan('service', [$spec]);
    $budget = 1;
    $result = $supervisor->reconcileChannel($stored, $config, $testPlan, $budget);
    check($result['spawned'] === 1, 'supervisor spawn');
    $task = $store->getTask('test:main');
    check($task !== null && $task['state'] === 'RUNNING' && (int)$task['pid'] > 0, 'task running');
    $stop = $supervisor->stopChannel('test');
    check($stop['stopped'] === 1, 'supervisor stop');
    $task = $store->getTask('test:main');
    check($task !== null && $task['state'] === 'STOPPED', 'task stopped');

    // T3-01：健康失败（DEGRADED）不被 reconcile 覆盖成 RUNNING；持续超过阈值升级为重启。
    if (DIRECTORY_SEPARATOR === '/') {
        $healthStore = StateStore::open($tmp . '/health-supervisor.sqlite');
        $healthSup = new Supervisor($healthStore, $backend);
        $healthStore->upsertChannel('hlt', 'transcode', 'digest', true);
        $healthConfig = new ChannelConfig('hlt', 'transcode', '', '', [], 'digest');
        $healthSpec = new ProcessSpec(
            role: 'main',
            binary: PHP_BINARY,
            argv: [PHP_BINARY, '-r', 'sleep(30);'],
            health: [],
            labels: ['restartInterval' => 'off', 'restartJitter' => '0s'],
        );
        $healthPlan = new TaskPlan('service', [$healthSpec]);
        $healthBudget = 1;
        $healthSup->reconcileChannel($healthStore->getChannel('hlt'), $healthConfig, $healthPlan, $healthBudget);
        $healthTask = $healthStore->getTask('hlt:main');
        check($healthTask !== null && (int)$healthTask['pid'] > 0, 't301 supervisor spawned for health');
        $healthStore->updateTask('hlt:main', ['state' => 'DEGRADED', 'stall_since' => time(), 'stall_timeout' => 10]);
        $healthBudget = 1;
        $healthSup->reconcileChannel($healthStore->getChannel('hlt'), $healthConfig, $healthPlan, $healthBudget);
        $healthTask = $healthStore->getTask('hlt:main');
        check(($healthTask['state'] ?? '') === 'DEGRADED', 't301 degraded state preserved by reconcile');
        $healthStore->updateTask('hlt:main', ['state' => 'DEGRADED', 'stall_since' => time() - 60, 'stall_timeout' => 10]);
        $healthBudget = 1;
        $healthSup->reconcileChannel($healthStore->getChannel('hlt'), $healthConfig, $healthPlan, $healthBudget);
        $healthTask = $healthStore->getTask('hlt:main');
        check(
            ($healthTask['state'] ?? '') === 'BACKOFF' && (int)($healthTask['next_attempt_at'] ?? 0) > time(),
            't301 degraded restart enters backoff'
        );
        $restartEvents = array_values(array_filter(
            $healthStore->listEvents('hlt', 50),
            static fn (array $e): bool => ($e['kind'] ?? '') === 'task.restart'
        ));
        check($restartEvents !== [] && (string)($restartEvents[0]['reason'] ?? '') === 'health', 't301 degraded restart event');
        $healthSup->stopChannel('hlt');
    }

    // T3-03：退避与熔断——退出失败按策略指数退避，达到上限进入 QUARANTINED，窗口到期半开重试。
    if (DIRECTORY_SEPARATOR === '/') {
        $boStore = StateStore::open($tmp . '/backoff.sqlite');
        $boSup = new Supervisor($boStore, $backend);
        $boStore->upsertChannel('bo', 'transcode', 'digest', true);
        $boConfig = new ChannelConfig('bo', 'transcode', '', '', [], 'digest');
        $boSpec = new ProcessSpec(
            role: 'main',
            binary: PHP_BINARY,
            argv: [PHP_BINARY, '-r', 'exit(3);'],
            health: [],
            restart: new \Streaming\Contract\RestartPolicy(
                initialDelayMs: 1000,
                maxDelayMs: 60000,
                maxAttempts: 5,
                windowMs: 600000,
                circuitOpenMs: 900000,
            ),
            labels: ['restartInterval' => 'off', 'restartJitter' => '0s'],
        );
        $boPlan = new TaskPlan('service', [$boSpec]);
        $boBudget = 1;
        $boSup->reconcileChannel($boStore->getChannel('bo'), $boConfig, $boPlan, $boBudget);
        $boStates = [];
        for ($i = 0; $i < 10; $i++) {
            usleep(200000);
            $boTask = $boStore->getTask('bo:main');
            if ($boTask !== null && ($boTask['state'] ?? '') === 'BACKOFF') {
                $boStore->updateTask('bo:main', ['next_attempt_at' => time() - 1]);
            }
            $boBudget = 1;
            $boSup->reconcileChannel($boStore->getChannel('bo'), $boConfig, $boPlan, $boBudget);
            $boTask = $boStore->getTask('bo:main');
            $boStates[] = (string)($boTask['state'] ?? '') . ':' . (int)($boTask['attempts'] ?? 0);
            if (($boTask['state'] ?? '') === 'QUARANTINED') {
                break;
            }
        }
        check(in_array('QUARANTINED:5', $boStates, true), 't303 backoff escalates to quarantine', implode(',', $boStates));
        $boTask = $boStore->getTask('bo:main');
        check((int)($boTask['next_attempt_at'] ?? 0) >= time() + 800, 't303 quarantine opens circuit for window');
        $boEvents = array_column($boStore->listEvents('bo', 100), 'kind');
        check(in_array('task.quarantined', $boEvents, true), 't303 quarantine event');
        // 熔断窗口到期：半开重试，清零 attempts 并重新拉起。
        $boStore->updateTask('bo:main', ['next_attempt_at' => time() - 1]);
        $boBudget = 1;
        $boSup->reconcileChannel($boStore->getChannel('bo'), $boConfig, $boPlan, $boBudget);
        $boEvents = array_column($boStore->listEvents('bo', 100), 'kind');
        check(in_array('task.quarantine.retry', $boEvents, true), 't303 quarantine half-open retry', implode(',', $boEvents));
        $boSup->stopChannel('bo');
    }

    // T3-04：孤儿回收——只终止本安装目录下未被任务表跟踪、且身份复核通过的转码子进程。
    // R3：控制面辅助进程（tva-publish-finalize 等）即使命令行带 media 路径也不得被回收。
    if (DIRECTORY_SEPARATOR === '/') {
        $orphanRoot = $tmp . '/orphan-reclaim';
        @mkdir($orphanRoot . '/var/media/hls/zombie', 0700, true);
        @mkdir($orphanRoot . '/var/media/hls/keep', 0700, true);
        @mkdir($orphanRoot . '/bin', 0700, true);
        // 用名为 ffmpeg 的包装脚本模拟泄漏的转码子进程（可执行/身份白名单；不依赖具体二进制）。
        $fakeFfmpeg = $orphanRoot . '/bin/ffmpeg';
        $fakeFinalize = $orphanRoot . '/bin/tva-publish-finalize';
        file_put_contents($fakeFfmpeg, "#!/bin/sh\nwhile :; do :; done\n");
        @chmod($fakeFfmpeg, 0755);
        file_put_contents($fakeFinalize, "#!/bin/sh\nwhile :; do :; done\n");
        @chmod($fakeFinalize, 0755);
        $orphanSpawn = static function (string $program, string $marker) {
            @file_put_contents($marker, "x\n");
            $proc = @proc_open(
                [$program, '-f', $marker],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
            return is_resource($proc) ? $proc : null;
        };
        $orphanProc = $orphanSpawn($fakeFfmpeg, $orphanRoot . '/var/media/hls/zombie/seg.ts');
        $trackedProc = $orphanSpawn($fakeFfmpeg, $orphanRoot . '/var/media/hls/keep/seg.ts');
        $helperProc = $orphanSpawn($fakeFinalize, $orphanRoot . '/var/media/hls/zombie/helper.ts');
        usleep(400000);
        $orphanPid = (int)(proc_get_status($orphanProc)['pid'] ?? 0);
        $trackedPid = (int)(proc_get_status($trackedProc)['pid'] ?? 0);
        $helperPid = (int)(proc_get_status($helperProc)['pid'] ?? 0);
        check($orphanPid > 0 && $trackedPid > 0 && $helperPid > 0, 't304 orphan fixture spawned');
        $reclaimed = \Streaming\Kernel\OrphanReclaimer::reclaim($orphanRoot, [$trackedPid, $helperPid], getmypid());
        check(
            count($reclaimed) === 1 && $reclaimed[0]['pid'] === $orphanPid && $reclaimed[0]['killed'] === true,
            't304 orphan reclaimed with identity check',
            json_encode($reclaimed)
        );
        check(($reclaimed[0]['channel'] ?? '') === 'zombie', 't304 orphan channel derived');
        usleep(300000);
        check((proc_get_status($orphanProc)['running'] ?? true) === false, 't304 orphan process terminated');
        check((proc_get_status($trackedProc)['running'] ?? false) === true, 't304 tracked process untouched');
        check((proc_get_status($helperProc)['running'] ?? false) === true, 'r3 control helper process untouched');
        // 即使扫描结果把 finalize 当孤儿返回，回收器自身也必须跳过控制面辅助进程。
        $forced = \Streaming\Kernel\OrphanReclaimer::reclaim(
            $orphanRoot,
            [$trackedPid],
            getmypid(),
            static fn (): array => [[
                'pid' => $helperPid,
                'cmd' => '/usr/bin/frankenphp php-cli ' . $fakeFinalize . ' {"target":"' . $orphanRoot . '/var/media/x"}',
            ]],
            [$fakeFfmpeg]
        );
        check(
            $forced === [] && (proc_get_status($helperProc)['running'] ?? false) === true,
            'r3 reclaimer skips control helper even if scan suggests it'
        );
        foreach ([$trackedProc, $helperProc, $orphanProc] as $proc) {
            if (is_resource($proc) && (proc_get_status($proc)['running'] ?? false) === true) {
                proc_terminate($proc, 9);
            }
            if (is_resource($proc)) {
                @proc_close($proc);
            }
        }
    }

    // P1-4b：effective spec/target 变化时滚动重启存活进程，且不会在下一轮重复重启。
    if (DIRECTORY_SEPARATOR === '/') {
        $specChgStore = StateStore::open($tmp . '/p1-4b-spec.sqlite');
        $specChgSup = new Supervisor($specChgStore, $backend);
        $specChgStore->upsertChannel('fchg', 'transcode', 'digest', true);
        $specChgCfg = new ChannelConfig('fchg', 'transcode', '', '', [], 'digest');
        $specChgMake = static function (string $target): ProcessSpec {
            return new ProcessSpec(
                role: 'main',
                binary: '/bin/sleep',
                argv: ['/bin/sleep', '30'],
                labels: ['restartInterval' => 'off', 'restartJitter' => '0s', 'target' => $target]
            );
        };
        $specChgBudget = 1;
        $specChgSup->reconcileChannel($specChgStore->getChannel('fchg'), $specChgCfg, new TaskPlan('service', [$specChgMake('/tmp/old-root')]), $specChgBudget);
        $specChgTask1 = $specChgStore->getTask('fchg:main');
        $specChgPid1 = (int)($specChgTask1['pid'] ?? 0);
        $specChgHash1 = (string)($specChgTask1['spec_hash'] ?? '');
        $specChgRuns1 = count($specChgStore->listRuns('fchg', 50));
        usleep(200000);
        $specChgBudget = 1;
        $specChgSup->reconcileChannel($specChgStore->getChannel('fchg'), $specChgCfg, new TaskPlan('service', [$specChgMake('/tmp/new-root')]), $specChgBudget);
        $specChgTask2 = $specChgStore->getTask('fchg:main');
        $specChgPid2 = (int)($specChgTask2['pid'] ?? 0);
        $specChgHash2 = (string)($specChgTask2['spec_hash'] ?? '');
        $specChgRuns2 = count($specChgStore->listRuns('fchg', 50));
        $specRestart = null;
        foreach ($specChgStore->listEvents('fchg', 100) as $specChgEvent) {
            if (($specChgEvent['kind'] ?? '') === 'task.restart' && ($specChgEvent['reason'] ?? '') === 'spec') {
                $specRestart = $specChgEvent;
                break;
            }
        }
        check(
            $specChgPid1 > 0 && $specChgPid2 > 0 && $specChgPid2 !== $specChgPid1
                && $specChgHash2 !== $specChgHash1 && $specChgRuns2 === $specChgRuns1 + 1
                && $specRestart !== null,
            'p1-4b spec change triggers rolling restart and updates spec hash',
            json_encode([
                'pid1' => $specChgPid1, 'pid2' => $specChgPid2,
                'hash1' => $specChgHash1, 'hash2' => $specChgHash2,
                'runs' => [$specChgRuns1, $specChgRuns2], 'restart' => $specRestart['reason'] ?? null,
            ])
        );
        $specChgBudget = 1;
        $specChgSup->reconcileChannel($specChgStore->getChannel('fchg'), $specChgCfg, new TaskPlan('service', [$specChgMake('/tmp/new-root')]), $specChgBudget);
        $specChgTask3 = $specChgStore->getTask('fchg:main');
        $specChgRuns3 = count($specChgStore->listRuns('fchg', 50));
        check(
            (int)($specChgTask3['pid'] ?? 0) === $specChgPid2 && $specChgRuns3 === $specChgRuns2,
            'p1-4b unchanged spec does not restart again'
        );
        $specChgSup->stopChannel('fchg');
    } else {
        check(true, 'p1-4b spec change triggers rolling restart and updates spec hash (linux only)');
        check(true, 'p1-4b unchanged spec does not restart again (linux only)');
    }

    // W38（T6-03）：multi-pass 运行时——第一遍 EXITED_OK 后第二遍才启动，结束后清理 passlog。
    if (DIRECTORY_SEPARATOR === '/') {
        $mpStore = StateStore::open($tmp . '/mp-runtime.sqlite');
        $mpSup = new Supervisor($mpStore, $backend);
        $mpStore->upsertChannel('mp', 'transcode', 'digest', true);
        $mpConfig = new ChannelConfig('mp', 'transcode', '', '', [], 'digest');
        $passlogPrefix = $tmp . '/passlog/mp-test';
        @mkdir($tmp . '/passlog', 0700, true);
        file_put_contents($passlogPrefix . '-0.log', 'x');
        $pass1Spec = new ProcessSpec(
            role: 'pass1',
            binary: '/bin/sh',
            argv: ['/bin/sh', '-c', 'exit 0'],
            labels: ['passlog' => $passlogPrefix],
        );
        $mainSpec = new ProcessSpec(
            role: 'main',
            binary: '/bin/sh',
            argv: ['/bin/sh', '-c', 'sleep 30'],
            dependsOn: ['pass1'],
            labels: ['afterBatch' => 'pass1', 'passlog' => $passlogPrefix],
        );
        $mpPlan2 = new TaskPlan('service', [$pass1Spec, $mainSpec]);
        $mpBudget = 2;
        $mpSup->reconcileChannel($mpStore->getChannel('mp'), $mpConfig, $mpPlan2, $mpBudget);
        $mpTask1 = $mpStore->getTask('mp:pass1');
        $mpTaskMain = $mpStore->getTask('mp:main');
        check(($mpTask1['state'] ?? '') === 'RUNNING', 'w38 mp pass1 started');
        check(in_array((string)($mpTaskMain['state'] ?? ''), ['PENDING', 'BACKOFF'], true), 'w38 mp main waits for pass1');
        usleep(1200000);
        $mpBudget = 2;
        $mpSup->reconcileChannel($mpStore->getChannel('mp'), $mpConfig, $mpPlan2, $mpBudget);
        $mpTask1 = $mpStore->getTask('mp:pass1');
        $mpTaskMain = $mpStore->getTask('mp:main');
        check(($mpTask1['state'] ?? '') === 'EXITED_OK', 'w38 mp pass1 exits ok');
        check(($mpTaskMain['state'] ?? '') === 'RUNNING', 'w38 mp main starts after pass1');
        $mpSup->stopChannel('mp');
        check(glob($passlogPrefix . '*') === [], 'w38 mp passlog cleaned after main');
    }

    // T4-53（C1）：已停止的任务再次 reconcile 不得重复写 task.stopped（否则事件表无限膨胀）。
    // 用独立库与独立频道，避免影响后续依赖 test:main 的用例。
    $dedupeStore = StateStore::open($tmp . '/dedupe-state.sqlite');
    $dedupeStore->upsertChannel('dd', 'transcode', 'digest', true);
    $dedupeSupervisor = new Supervisor($dedupeStore, $backend);
    $dedupeConfig = new ChannelConfig('dd', 'transcode', '', '', [], 'digest');
    $dedupeSpec = new ProcessSpec(
        role: 'main',
        binary: PHP_BINARY,
        argv: [PHP_BINARY, '-r', 'sleep(30);'],
        health: [],
        labels: ['restartInterval' => 'off', 'restartJitter' => '0s'],
    );
    $dedupeBudget = 1;
    $dedupeSupervisor->reconcileChannel($dedupeStore->getChannel('dd'), $dedupeConfig, new TaskPlan('service', [$dedupeSpec]), $dedupeBudget);
    $dedupeSupervisor->stopChannel('dd');
    $dedupeEvents = static fn (): int => count(array_filter(
        $dedupeStore->listEvents('dd', 200),
        static fn (array $e): bool => ($e['kind'] ?? '') === 'task.stopped'
    ));
    $beforeEvents = $dedupeEvents();
    $dedupeSupervisor->reconcileChannel($dedupeStore->getChannel('dd'), $dedupeConfig, new TaskPlan('service', []), $dedupeBudget);
    $stopAgain = $dedupeSupervisor->stopChannel('dd');
    check($stopAgain['stopped'] === 0, 't453 already-stopped task is not stopped again');
    check($dedupeEvents() === $beforeEvents, 't453 no duplicate task.stopped events on repeated reconcile');
    // 连续推进 10 个 reconcile 周期（模拟常驻 daemon 的 tick），事件数不得增长。
    for ($cycle = 0; $cycle < 10; $cycle++) {
        $dedupeSupervisor->reconcileChannel($dedupeStore->getChannel('dd'), $dedupeConfig, new TaskPlan('service', []), $dedupeBudget);
    }
    check($dedupeEvents() === $beforeEvents, 't453 ten reconcile cycles add no task.stopped events');
    check($dedupeStore->getTask('dd:main') === null, 't453 orphaned stopped task row removed after reconcile');

    $health = $store->healthCheck();
    check($health['integrity'] === 'ok', 'sqlite integrity');

    $controlConfig = [
        'paths' => [
            'root' => $root,
            'config' => $root . '/config',
            'encoding_params' => $root . '/config/encoding-params',
            'tvlist' => $tmp . '/tvlist',
            'logs' => $tmp . '/logs',
            'media' => $tmp . '/media',
            'state' => $db,
            'socket' => '',
        ],
        'ffmpeg' => PHP_BINARY,
        'ffprobe' => PHP_BINARY,
        'control' => ['listen' => 'tcp://127.0.0.1:19999'],
        'runtime' => ['tick_ms' => 1000, 'lease_ttl' => 5, 'max_spawn_per_cycle' => 0],
    ];
    @mkdir($tmp . '/tvlist', 0700, true);
    $engine = new \Streaming\Kernel\ReconcileEngine(
        store: $store,
        loader: new ConfigLoader(),
        planner: $planner,
        preflight: new PreflightRunner(),
        supervisor: $supervisor,
        context: $context,
        tvlistDir: $tmp . '/tvlist',
        skipPreflight: true,
    );
    $rawPlan = $engine->planRaw('raw-plan', $multiRaw, false);
    check(($rawPlan['config']->name ?? '') === 'raw-plan' && count($rawPlan['plan']->processes) === 1, 'planRaw dry-run');

    $server = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19999',
        $store,
        $engine,
        $supervisor,
        $context,
        $controlConfig,
        null,
        null,
    );
    $ping = $server->handle(['request_id' => 'req-test-ping', 'actor' => 'test', 'action' => 'ping', 'payload' => []]);
    check(($ping['ok'] ?? false) === true && isset($ping['data']['pid']), 'control ping');
    $duplicate = $server->handle(['request_id' => 'req-test-ping', 'actor' => 'test', 'action' => 'ping', 'payload' => []]);
    check(($duplicate['code'] ?? '') === 'duplicate', 'control idempotency');
    $doctor = $server->handle(['request_id' => 'req-test-doctor', 'actor' => 'test', 'action' => 'doctor', 'payload' => []]);
    check(($doctor['ok'] ?? false) === true, 'control doctor');
    check(count((array)($doctor['data']['tools'] ?? [])) === 5, 'control doctor lists tools');
    $doctorLines = \Streaming\Kernel\DoctorReport::lines((array)($doctor['data'] ?? []));
    $doctorText = implode("\n", $doctorLines);
    check(str_contains($doctorText, 'tool.ffmpeg:') && str_contains($doctorText, 'state:') && str_contains($doctorText, 'socket:'), 't419 doctor lines');

    // t431（B 档）：创建时指定 ID、立即落库、重复/非法/保留 422、编辑不可改。
    $idRaw = "#type transcode\n#enabled false\n#inputs.0.url rtsp://10.0.0.9/live/id\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path {$tmp}/id-media\n";
    $explicitSave = $server->handle([
        'request_id' => 'req-id-explicit', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'id-explicit', 'raw' => $idRaw, 'if_digest' => '', 'channel_id' => 'myid42'],
    ]);
    check(
        ($explicitSave['ok'] ?? false) === true && ($explicitSave['data']['channel_id'] ?? '') === 'myid42',
        't431 explicit channel id saved',
        (string)json_encode($explicitSave['data']['channel_id'] ?? $explicitSave['code'] ?? '')
    );
    $explicitRow = $store->getChannel('id-explicit');
    check(($explicitRow['channel_id'] ?? '') === 'myid42', 't431 explicit id persisted without reconcile');
    $explicitRaw = (string)@file_get_contents($tmp . '/tvlist/id-explicit.tvlist');
    check(str_contains($explicitRaw, "#id myid42\n"), 't431 id written as human note in tvlist');
    check(
        (string)\Streaming\Kernel\ConfigLoader::class !== ''
            && (new \Streaming\Kernel\ConfigLoader())->loadString($explicitRaw, 'id-explicit')->digest
                === (string)($explicitSave['data']['digest'] ?? ''),
        't431 digest matches file after id note'
    );
    $noteIgnored = (new \Streaming\Kernel\ConfigLoader())->loadString($explicitRaw, 'id-explicit');
    check($noteIgnored->get('outputs.0.type') === 'hls', 't431 tvlist parses normally with id note');
    // 手改 tvlist 的 #id 不能绕过唯一性：权威仍是状态库。
    file_put_contents(
        $tmp . '/tvlist/id-explicit.tvlist',
        (string)preg_replace('/^#id .+$/m', '#id other99', $explicitRaw)
    );
    $afterHandEdit = \Streaming\Kernel\ChannelIdResolver::occupied($store, $tmp . '/tvlist');
    check(
        isset($afterHandEdit['myid42']) && !isset($afterHandEdit['other99']),
        't431 tvlist id note cannot bypass uniqueness'
    );
    $occupiedIds = \Streaming\Kernel\ChannelIdResolver::occupied($store, $tmp . '/tvlist');
    check(isset($occupiedIds['myid42']), 't431 occupied set contains explicit id');

    $dupSave = $server->handle([
        'request_id' => 'req-id-dup', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'id-dup', 'raw' => $idRaw, 'if_digest' => '', 'channel_id' => 'myid42'],
    ]);
    check(($dupSave['code'] ?? '') === 'channel_id.taken' && ($dupSave['status'] ?? 0) === 422, 't431 duplicate id rejected');
    check(!is_file($tmp . '/tvlist/id-dup.tvlist'), 't431 rejected create leaves no config file');

    $reservedSave = $server->handle([
        'request_id' => 'req-id-reserved', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'id-reserved', 'raw' => $idRaw, 'if_digest' => '', 'channel_id' => 'admin'],
    ]);
    check(($reservedSave['code'] ?? '') === 'channel_id.reserved' && ($reservedSave['status'] ?? 0) === 422, 't431 reserved id rejected');

    $invalidSave = $server->handle([
        'request_id' => 'req-id-invalid', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'id-invalid', 'raw' => $idRaw, 'if_digest' => '', 'channel_id' => 'ab'],
    ]);
    check(($invalidSave['code'] ?? '') === 'channel_id.invalid', 't431 invalid id rejected');

    $immutableSave = $server->handle([
        'request_id' => 'req-id-immutable', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'id-explicit', 'raw' => $idRaw, 'if_digest' => '', 'channel_id' => 'other99'],
    ]);
    check(($immutableSave['code'] ?? '') === 'channel_id.immutable' && ($immutableSave['status'] ?? 0) === 422, 't431 id immutable on edit');
    $sameIdSave = $server->handle([
        'request_id' => 'req-id-same', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'id-explicit', 'raw' => $idRaw, 'if_digest' => '', 'channel_id' => 'myid42'],
    ]);
    check(($sameIdSave['ok'] ?? false) === true, 't431 same id allowed on edit');
    check(($store->getChannel('id-explicit')['channel_id'] ?? '') === 'myid42', 't431 id unchanged after edit');

    $suggestedId = \Streaming\Kernel\ChannelIdResolver::suggest($store, $tmp . '/tvlist', '央视 1 套');
    check(strlen($suggestedId) >= 4 && \Streaming\Kernel\ChannelId::isValid($suggestedId), 't431 suggest returns valid unused id');
    check($suggestedId !== 'myid42', 't431 suggest avoids occupied id');


    $saveRaw = <<<TV
#type transcode
#enabled false
#inputs.0.url rtsp://10.0.0.21/live/api
#outputs.0.name hls
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path {$tmp}/api-hls
TV;
    $saved = $server->handle([
        'request_id' => 'req-config-save-1',
        'actor' => 'test',
        'action' => 'config.save',
        'payload' => ['channel' => 'api-save', 'raw' => $saveRaw, 'if_digest' => ''],
    ]);
    check(($saved['ok'] ?? false) === true && strlen((string)($saved['data']['digest'] ?? '')) === 64, 'config save');
    check(is_file($tmp . '/tvlist/api-save.tvlist'), 'config file written');

    $enabledSave = $server->handle([
        'request_id' => 'req-config-save-enabled',
        'actor' => 'test',
        'action' => 'config.save',
        'payload' => [
            'channel' => 'api-save',
            'raw' => str_replace('#enabled false', '#enabled true', $saveRaw),
            'if_digest' => (string)($saved['data']['digest'] ?? ''),
        ],
    ]);
    check(($enabledSave['data']['channel_state']['desired_state'] ?? '') === 'on', 'config enabled applies');

    $conflict = $server->handle([
        'request_id' => 'req-config-save-2',
        'actor' => 'test',
        'action' => 'config.save',
        'payload' => ['channel' => 'api-save', 'raw' => $saveRaw, 'if_digest' => 'deadbeef'],
    ]);
    check(($conflict['code'] ?? '') === 'config.conflict' && ($conflict['status'] ?? 0) === 409, 'config conflict');

    $invalid = $server->handle([
        'request_id' => 'req-config-save-3',
        'actor' => 'test',
        'action' => 'config.save',
        'payload' => ['channel' => 'api-save', 'raw' => "#inputs.0.url rtsp://x\n"],
    ]);
    check(($invalid['code'] ?? '') === 'config.invalid', 'config invalid');

    // 五条写操作约定（T4-04/T4-13 回归）：dry-run、.staging 原子写、if_digest 409、归档、Web 不直写。
    $savedRaw = (string)file_get_contents($tmp . '/tvlist/api-save.tvlist');
    check(str_contains($savedRaw, '#enabled true'), 'write contract save replaced content');
    check(glob($tmp . '/tvlist/api-save.tvlist.staging-*') === [], 'write contract no staging residue');
    check((string)file_get_contents($tmp . '/tvlist/api-save.tvlist') === $savedRaw, 'write contract conflict left file intact');
    check(!str_contains((string)file_get_contents($tmp . '/tvlist/api-save.tvlist'), 'rtsp://x'), 'write contract invalid rejected before write');
    $beforeWebPut = (string)file_get_contents($tmp . '/tvlist/api-save.tvlist');
    // Web 层 PUT 必须经控制面转发；控制面无 daemon 时返回 503，且 tvlist 不被改动。
    $webKernel = new \Streaming\Http\HttpKernel(
        $controlConfig, $store, $engine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19998'), $context, null, null
    );
    $forwardMethod = new ReflectionMethod($webKernel, 'forward');
    $webForward = $forwardMethod->invoke($webKernel, 'config.save', ['channel' => 'api-save', 'raw' => "#type transcode\n#enabled true\n"]);
    check(($webForward['code'] ?? '') === 'control.unavailable', 'write contract web goes through control plane');
    check((string)file_get_contents($tmp . '/tvlist/api-save.tvlist') === $beforeWebPut, 'write contract web did not write tvlist directly');

    check(count($store->listEvents('api-save', 20)) >= 1, 'config event stored');

    $deleted = $server->handle([
        'request_id' => 'req-config-delete-1',
        'actor' => 'test',
        'action' => 'config.delete',
        'payload' => ['channel' => 'api-save'],
    ]);
    check(($deleted['ok'] ?? false) === true && !is_file($tmp . '/tvlist/api-save.tvlist'), 'config delete');
    check(is_dir($tmp . '/tvlist/.archive'), 'config archive dir');
    $archived = glob($tmp . '/tvlist/.archive/api-save.*.tvlist');
    check($archived !== [] && str_contains((string)file_get_contents((string)$archived[0]), '#type transcode'), 'write contract delete archived content');

    // 2026-12-24：删除归档目标唯一化，不覆盖已有归档（同秒删除/重建/再删除）。
    $archTargetMethod = new ReflectionMethod(\Streaming\Control\ControlServer::class, 'archiveTarget');
    $archProbeDir = $tmp . '/archive-probe';
    @mkdir($archProbeDir, 0700, true);
    $archProbe1 = (string)$archTargetMethod->invoke($server, $archProbeDir, 'archprobe');
    file_put_contents($archProbe1, "old-1\n");
    $archProbe2 = (string)$archTargetMethod->invoke($server, $archProbeDir, 'archprobe');
    file_put_contents($archProbe2, "old-2\n");
    $archProbe3 = (string)$archTargetMethod->invoke($server, $archProbeDir, 'archprobe');
    check(
        $archProbe1 !== $archProbe2 && $archProbe2 !== $archProbe3 && $archProbe3 !== $archProbe1
            && (string)file_get_contents($archProbe1) === "old-1\n"
            && (string)file_get_contents($archProbe2) === "old-2\n"
            && !file_exists($archProbe3),
        '2026-12-24 archive target never overwrites existing archives',
        basename($archProbe1) . ',' . basename($archProbe2) . ',' . basename($archProbe3)
    );
    $archSameChan = 'archsame';
    file_put_contents($tmp . '/tvlist/' . $archSameChan . '.tvlist', "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/arch\n");
    @mkdir($tmp . '/tvlist/.archive', 0700, true);
    $archSameOld = $tmp . '/tvlist/.archive/' . $archSameChan . '.' . date('YmdHis') . '.tvlist';
    file_put_contents($archSameOld, "pre-existing\n");
    $archSameDel = $server->handle([
        'request_id' => 'req-arch-same-delete', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => $archSameChan],
    ]);
    $archSameNew = (string)($archSameDel['data']['archived_to'] ?? '');
    check(
        ($archSameDel['ok'] ?? false) === true && $archSameNew !== ''
            && $archSameNew !== $archSameOld
            && (string)@file_get_contents($archSameOld) === "pre-existing\n"
            && str_contains((string)@file_get_contents($archSameNew), '#type transcode'),
        '2026-12-24 delete archives to a new file and keeps existing archive',
        'new=' . basename($archSameNew) . ' code=' . (string)($archSameDel['code'] ?? '')
    );

    // 2026-12-24：停止确认失败时 ProcessBackend::stop 返回 false 且不关闭句柄。
    // 用真实子进程 + 非致命信号（0）策略模拟“信号已发但进程仍存活”，不依赖不可杀进程。
    if (DIRECTORY_SEPARATOR === '/') {
        $stopNull = '/dev/null';
        $stopChild = proc_open(
            ['/bin/sleep', '30'],
            [0 => ['file', $stopNull, 'r'], 1 => ['file', $stopNull, 'w'], 2 => ['file', $stopNull, 'w']],
            $stopPipes
        );
        $stopChildPid = is_resource($stopChild) ? (int)(proc_get_status($stopChild)['pid'] ?? 0) : 0;
        $stopFakeHandle = new \Streaming\Infrastructure\ProcessHandle(
            resource: is_resource($stopChild) ? $stopChild : null,
            pid: $stopChildPid,
            pgid: $stopChildPid,
            startTicks: \Streaming\Infrastructure\ProcessIdentity::startTicks($stopChildPid),
            bootId: \Streaming\Infrastructure\ProcessIdentity::bootId(),
            logPath: '',
            role: 'main',
            channel: 'stopcheck',
        );
        $stopFalse = $backend->stop($stopFakeHandle, new \Streaming\Contract\StopPolicy(0, 20, 0, 20));
        check(
            is_resource($stopChild) && $stopChildPid > 0 && $stopFalse === false && $stopFakeHandle->isAlive() === true,
            '2026-12-24 ProcessBackend stop returns false while process alive'
        );
        if (is_resource($stopChild)) {
            @proc_terminate($stopChild, 9);
        }
        $stopFakeHandle->close();
    } else {
        check(true, '2026-12-24 ProcessBackend stop returns false while process alive (linux only)');
    }

    // 2026-12-24：实例未停稳时删除返回 409 config.delete_busy，不归档、不清源池、保留任务与句柄。
    if (DIRECTORY_SEPARATOR === '/') {
        $busyChan = 'busydel';
        file_put_contents($tmp . '/tvlist/' . $busyChan . '.tvlist', "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/busy\n");
        $store->upsertChannel($busyChan, 'transcode', 'busy-digest', false, $busyChan);
        $store->syncSources($busyChan, [['url' => 'rtsp://127.0.0.1/busy']]);
        $store->upsertTask($busyChan . ':main', $busyChan, 'main', 'on', 'busyhash');
        $busyChild = proc_open(
            ['/bin/sleep', '30'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $busyPipes
        );
        $busyPid = is_resource($busyChild) ? (int)(proc_get_status($busyChild)['pid'] ?? 0) : 0;
        $busyHandle = new \Streaming\Infrastructure\ProcessHandle(
            resource: is_resource($busyChild) ? $busyChild : null,
            pid: $busyPid,
            pgid: $busyPid,
            startTicks: \Streaming\Infrastructure\ProcessIdentity::startTicks($busyPid),
            bootId: \Streaming\Infrastructure\ProcessIdentity::bootId(),
            logPath: '',
            role: 'main',
            channel: $busyChan,
        );
        $store->updateTask($busyChan . ':main', ['state' => 'RUNNING', 'pid' => $busyPid, 'pgid' => $busyPid]);
        $busyPolicy = new \Streaming\Contract\StopPolicy(0, 20, 0, 20);
        $busySupervisor = new \Streaming\Kernel\Supervisor($store, $backend, null, $busyPolicy);
        $busyServer = new \Streaming\Control\ControlServer(
            'tcp://127.0.0.1:19996',
            $store,
            $engine,
            $busySupervisor,
            $context,
            $controlConfig,
            null,
            null,
        );
        $busyDel = $busyServer->handle([
            'request_id' => 'req-busy-delete', 'actor' => 'test', 'action' => 'config.delete',
            'payload' => ['channel' => $busyChan],
        ]);
        $busyArchived = glob($tmp . '/tvlist/.archive/' . $busyChan . '.*.tvlist') ?: [];
        $busyTaskAfter = $store->getTask($busyChan . ':main');
        check(
            ($busyDel['ok'] ?? true) === false && ($busyDel['code'] ?? '') === 'config.delete_busy'
                && (int)($busyDel['status'] ?? 0) === 409
                && is_file($tmp . '/tvlist/' . $busyChan . '.tvlist')
                && $busyArchived === []
                && count($store->listSources($busyChan)) === 1
                && (string)($busyTaskAfter['state'] ?? '') === 'RUNNING'
                && (int)($busyTaskAfter['pid'] ?? 0) === $busyPid
                && $busyHandle->isAlive() === true,
            '2026-12-24 delete busy returns 409 without archiving or source cleanup',
            'code=' . (string)($busyDel['code'] ?? '') . ' archived=' . count($busyArchived)
        );
        // 已登记句柄（spawn 后）在 stop false 时保留，且 stopChannel 报告 stuck。
        $busyHandlesProp = new ReflectionProperty(\Streaming\Kernel\Supervisor::class, 'handles');
        $busyHandlesProp->setValue($busySupervisor, [$busyChan . ':main' => $busyHandle]);
        $busyStopResult = $busySupervisor->stopChannel($busyChan);
        $busyHandlesAfter = (array)$busyHandlesProp->getValue($busySupervisor);
        $busyTaskAfterStop = $store->getTask($busyChan . ':main');
        check(
            isset($busyHandlesAfter[$busyChan . ':main'])
                && in_array('main:' . $busyPid, (array)($busyStopResult['stuck'] ?? []), true)
                && (string)($busyTaskAfterStop['state'] ?? '') === 'RUNNING'
                && (int)($busyTaskAfterStop['pid'] ?? 0) === $busyPid,
            '2026-12-24 stop false keeps registered handle/task and reports stuck'
        );
        if (is_resource($busyChild)) {
            @proc_terminate($busyChild, 9);
        }
        $busyHandle->close();
        $store->deleteTask($busyChan . ':main');
        $store->syncSources($busyChan, []);
        @unlink($tmp . '/tvlist/' . $busyChan . '.tvlist');
        $store->pdo()->exec("DELETE FROM channels WHERE name = '" . $busyChan . "'");
    } else {
        check(true, '2026-12-24 delete busy returns 409 without archiving (linux only)');
    }

    // 2026-12-24：删除顺序必须是“停全部实例 → 检查 stuck → 归档”，避免先归档后停失败。
    $ctrlDeleteSrc = (string)@file_get_contents($root . '/src/Control/ControlServer.php');
    $ctrlDeleteStart = strpos($ctrlDeleteSrc, 'private function deleteConfig');
    $ctrlDeleteSlice = $ctrlDeleteStart === false ? '' : substr($ctrlDeleteSrc, $ctrlDeleteStart);
    $ctrlStopPos = strpos($ctrlDeleteSlice, 'stopChannel($channel)');
    $ctrlBusyPos = strpos($ctrlDeleteSlice, 'config.delete_busy');
    $ctrlRenamePos = strpos($ctrlDeleteSlice, '@rename($path, $target)');
    check(
        $ctrlStopPos !== false && $ctrlBusyPos !== false && $ctrlRenamePos !== false
            && $ctrlStopPos < $ctrlBusyPos && $ctrlBusyPos < $ctrlRenamePos,
        '2026-12-24 delete stops and checks stuck before archiving'
    );

    // 2026-12-24：归档后的清理失败返回 config.delete_partial（区分于归档前失败），重试删除明确 404。
    $partChan = 'partdel';
    file_put_contents($tmp . '/tvlist/' . $partChan . '.tvlist', "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/part\n");
    $store->pdo()->exec(
        "CREATE TRIGGER tva_force_cleanup_fail BEFORE INSERT ON task_events "
        . "WHEN NEW.kind = 'config.deleted' BEGIN SELECT RAISE(ABORT, 'forced cleanup failure'); END"
    );
    $partDel = $server->handle([
        'request_id' => 'req-partial-delete', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => $partChan],
    ]);
    $store->pdo()->exec('DROP TRIGGER IF EXISTS tva_force_cleanup_fail');
    $partArchived = glob($tmp . '/tvlist/.archive/' . $partChan . '.*.tvlist') ?: [];
    $partRetry = $server->handle([
        'request_id' => 'req-partial-delete-retry', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => $partChan],
    ]);
    check(
        ($partDel['ok'] ?? true) === false && ($partDel['code'] ?? '') === 'config.delete_partial'
            && str_contains((string)($partDel['message'] ?? ''), '配置已归档为')
            && !is_file($tmp . '/tvlist/' . $partChan . '.tvlist') && $partArchived !== []
            && ($partRetry['code'] ?? '') === 'config.not_found',
        '2026-12-24 post-archive cleanup failure is reported as partial, not retryable config-preserved',
        'code=' . (string)($partDel['code'] ?? '') . ' retry=' . (string)($partRetry['code'] ?? '')
    );

    // 2026-12-24：删除成功清理源池与内存输出；磁盘输出目录、发布入口保留。
    $delCfgDir = $tmp . '/del-config';
    @mkdir($delCfgDir, 0700, true);
    $delPublishFile = $delCfgDir . '/publish.json';
    file_put_contents($delPublishFile, (string)json_encode([
        'entries' => [[
            'id' => 'pub-del', 'channel' => 'memdel', 'channel_id' => 'memdel', 'output' => 'hls',
            'kind' => 'HLS', 'mode' => 'frampp-subpath', 'url' => '', 'access' => 'intranet',
        ]],
        'updated_at' => time(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $delCfg = $controlConfig;
    $delCfg['paths']['config'] = $delCfgDir;
    $delCfg['storage'] = [
        'tmpfs' => ['serviceRoot' => 'svc-del', 'preferMount' => ''],
        'memorySweepSeconds' => 15,
        'memoryHotInterval' => 1,
    ];
    $delServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19997',
        $store,
        $engine,
        $supervisor,
        $context,
        $delCfg,
        static function (array $entries, bool $selfTest): array {
            return ['applied' => true, 'mode' => 'access_filter', 'groups' => count($entries), 'site' => '/tmp/fake-del.caddy', 'rules' => [], 'backup' => ''];
        },
        null,
    );
    $delMemMount = $tmp . '/mem-del-mount';
    $delMemDir = $delMemMount . '/svc-del/memdel';
    @mkdir($delMemDir, 0700, true);
    file_put_contents($delMemDir . '/seg.ts', 'mem');
    $delDiskDir = $tmp . '/memdel-disk';
    @mkdir($delDiskDir, 0700, true);
    file_put_contents($delDiskDir . '/seg.ts', 'disk');
    file_put_contents(
        $tmp . '/tvlist/memdel.tvlist',
        "#type transcode\n#id memdel\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/memdel\n"
        . "#outputs.0.name hlsmem\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
        . "#outputs.0.storage.mode memory\n#outputs.0.storage.mount {$delMemMount}\n#outputs.0.storage.root {$delMemDir}\n"
        . "#outputs.1.name hlsdisk\n#outputs.1.type hls\n#outputs.1.profile h264-360\n#outputs.1.path {$delDiskDir}\n"
    );
    $store->upsertChannel('memdel', 'transcode', 'memdel-digest', false, 'memdel');
    $store->syncSources('memdel', [['url' => 'rtsp://127.0.0.1/memdel']]);
    $delMemResp = $delServer->handle([
        'request_id' => 'req-del-memory', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => 'memdel'],
    ]);
    $delPubJson = json_decode((string)@file_get_contents($delPublishFile), true);
    $delMemArchived = (string)($delMemResp['data']['archived_to'] ?? '');
    check(
        ($delMemResp['ok'] ?? false) === true
            && !is_dir($delMemDir) && !file_exists($delMemDir . '/seg.ts')
            && is_file($delDiskDir . '/seg.ts')
            && $store->listSources('memdel') === []
            && (($delPubJson['entries'] ?? null) === [])
            && (int)($delMemResp['data']['publish']['removed'] ?? 0) >= 1
            && !is_file($tmp . '/tvlist/memdel.tvlist')
            && $delMemArchived !== '' && is_file($delMemArchived),
        '2026-12-24 delete clears source pool and memory output, keeps disk output, removes publish entry',
        'code=' . (string)($delMemResp['code'] ?? '') . ' mem=' . (is_dir($delMemDir) ? 'left' : 'gone')
            . ' disk=' . (is_file($delDiskDir . '/seg.ts') ? 'kept' : 'gone')
            . ' sources=' . count($store->listSources('memdel'))
    );
    if ($delMemArchived !== '') {
        @unlink($delMemArchived);
    }
    $store->pdo()->exec("DELETE FROM channels WHERE name = 'memdel'");

    // 2026-12-24：频道名校验（中文/空格/开头短横线拒绝）与非法 tvlist 文件跳过、路径边界。
    $badNameRaw = "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/namecheck\n";
    $badNameAllRejected = true;
    foreach (['坏 频道', 'bad name', '-badname'] as $badIdx => $badName) {
        $badNameResp = $server->handle([
            'request_id' => 'req-bad-name-' . $badIdx, 'actor' => 'test', 'action' => 'config.save',
            'payload' => ['channel' => $badName, 'raw' => $badNameRaw, 'if_digest' => ''],
        ]);
        if (($badNameResp['ok'] ?? true) !== false || ($badNameResp['code'] ?? '') !== 'channel.invalid'
            || (int)($badNameResp['status'] ?? 0) !== 422) {
            $badNameAllRejected = false;
            break;
        }
    }
    check($badNameAllRejected, '2026-12-24 config save rejects chinese/space/leading-hyphen channel names');

    $invalidTvDir = $tmp . '/tvlist-invalid';
    @mkdir($invalidTvDir, 0700, true);
    foreach (['bad name', '坏文件', '-dash', str_repeat('a', 129)] as $invalidName) {
        file_put_contents($invalidTvDir . '/' . $invalidName . '.tvlist', $badNameRaw);
    }
    file_put_contents($invalidTvDir . '/good-name.tvlist', $badNameRaw);
    $nameFilesBase = array_map(
        static fn (string $f): string => basename($f),
        \Streaming\Kernel\ChannelName::tvlistFiles($invalidTvDir)
    );
    $badLoadRejected = false;
    try {
        (new \Streaming\Kernel\ConfigLoader())->loadFile($invalidTvDir . '/bad name.tvlist');
    } catch (\Throwable $e) {
        $badLoadRejected = str_contains($e->getMessage(), '频道文件名不合法');
    }
    check(
        $nameFilesBase === ['good-name.tvlist'] && $badLoadRejected,
        '2026-12-24 invalid tvlist filenames are skipped and rejected by loader',
        implode(',', $nameFilesBase)
    );
    $nameStore = StateStore::open($tmp . '/name-skip.sqlite');
    $nameEngine = new \Streaming\Kernel\ReconcileEngine(
        store: $nameStore,
        loader: new \Streaming\Kernel\ConfigLoader(),
        planner: $planner,
        preflight: new \Streaming\Kernel\PreflightRunner(),
        supervisor: new \Streaming\Kernel\Supervisor($nameStore, new ProcessBackend($tmp . '/name-skip-logs', $tmp . '/name-skip-media')),
        context: $context,
        tvlistDir: $invalidTvDir,
        skipPreflight: true,
    );
    $nameEngine->reconcileOnce(0);
    check(
        $nameStore->getChannel('bad name') === null && $nameStore->getChannel('坏文件') === null
            && $nameStore->getChannel('good-name') !== null,
        '2026-12-24 reconcile skips invalid tvlist files and keeps valid ones'
    );
    $planBadNameRejected = false;
    try {
        $engine->planRaw('../escape', "#type transcode\n", false);
    } catch (\Throwable $e) {
        $planBadNameRejected = str_contains($e->getMessage(), '频道名');
    }
    check($planBadNameRejected, '2026-12-24 planRaw rejects invalid channel name path');
    $spawnBadNameRejected = false;
    if (DIRECTORY_SEPARATOR === '/') {
        try {
            $backend->spawn(new ProcessSpec(role: 'main', binary: '/bin/true', argv: ['/bin/true']), '../escape');
        } catch (\Throwable $e) {
            $spawnBadNameRejected = str_contains($e->getMessage(), '频道名不合法');
        }
    } else {
        $spawnBadNameRejected = true;
    }
    check($spawnBadNameRejected, '2026-12-24 process backend rejects invalid channel name for log directory');

    $healthDir = $tmp . '/hls';
    @mkdir($healthDir, 0700, true);
    file_put_contents($healthDir . '/playlist.m3u8', "#EXTM3U\n");
    @touch($healthDir . '/playlist.m3u8', time() - 100);
    $store->upsertTask('health:main', 'health', 'main', 'on', 'hash');
    $store->updateTask('health:main', [
        'state' => 'RUNNING',
        'output_kind' => 'hls',
        'output_target' => $healthDir,
        'stall_timeout' => 1,
        'last_progress_at' => time() - 100,
    ]);
    $healthEngine = new \Streaming\Kernel\HealthEngine($store);
    $healthResult = $healthEngine->sample(true);
    $healthTask = $store->getTask('health:main');
    check($healthResult['degraded'] === 1, 'health degrade');
    check($healthTask !== null && $healthTask['state'] === 'DEGRADED', 'health task degraded');
    check($store->latestHealth('health') !== null, 'health sample stored');

    // T4-26：质量评估分级/滞后/宽限/恢复。
    $evalGap = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => 990,
        'started_at' => 0, 'previous_state' => 'ok', 'high' => 0, 'low' => 0,
    ]);
    check(($evalGap['metric'] ?? '') === 'segment-lag' && ($evalGap['factor'] ?? 0) > 4.0 && ($evalGap['state'] ?? '') === 'ok', 't426 factor computed, escalate needs 3 samples');
    check(($evalGap['high'] ?? 0) === 1, 't426 escalation counter');
    $evalCritical = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => 990,
        'started_at' => 0, 'previous_state' => 'ok', 'high' => 2, 'low' => 0,
    ]);
    check(($evalCritical['state'] ?? '') === 'critical' && ($evalCritical['escalated'] ?? false) === true, 't426 escalate to critical after 3');
    $evalRecover = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => 999,
        'started_at' => 0, 'previous_state' => 'critical', 'high' => 0, 'low' => 0,
    ]);
    check(($evalRecover['state'] ?? '') === 'critical' && ($evalRecover['low'] ?? 0) === 1, 't426 recovery needs 2 samples');
    $evalRecover2 = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => 999,
        'started_at' => 0, 'previous_state' => 'critical', 'high' => 0, 'low' => 1,
    ]);
    check(($evalRecover2['state'] ?? '') === 'bad' && ($evalRecover2['recovered'] ?? false) === true, 't426 recovery steps down one level');

    // T4-54：逐级回落带滞回（critical<2.25、bad<1.5、warn<0.8），不因阈值附近抖动反复升降。
    $evalCritNoise = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => 996,
        'started_at' => 0, 'previous_state' => 'critical', 'high' => 0, 'low' => 0,
    ]);
    check(($evalCritNoise['factor'] ?? 0) == 2.0 && ($evalCritNoise['state'] ?? '') === 'critical' && ($evalCritNoise['low'] ?? 0) === 1, 't454 critical hysteresis counts below 2.25');
    $evalCritDown = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => 998,
        'started_at' => 0, 'previous_state' => 'critical', 'high' => 0, 'low' => 0,
    ]);
    check(($evalCritDown['factor'] ?? 0) == 1.0 && ($evalCritDown['state'] ?? '') === 'critical' && ($evalCritDown['low'] ?? 0) === 1, 't454 critical still needs 2 samples even far below');
    $evalBadNoise = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 4, 'artifact_mtime' => 994,
        'started_at' => 0, 'previous_state' => 'bad', 'high' => 0, 'low' => 0,
    ]);
    check(($evalBadNoise['factor'] ?? 0) == 1.5 && ($evalBadNoise['state'] ?? '') === 'bad' && ($evalBadNoise['low'] ?? 0) === 0, 't454 bad noise at 1.5 stays bad');
    $evalBadDown = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 4, 'artifact_mtime' => 995,
        'started_at' => 0, 'previous_state' => 'bad', 'high' => 0, 'low' => 1,
    ]);
    check(($evalBadDown['factor'] ?? 0) == 1.25 && ($evalBadDown['state'] ?? '') === 'warn' && ($evalBadDown['recovered'] ?? false) === true, 't454 bad steps down to warn below 1.5');
    $evalCrit09 = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 10, 'artifact_mtime' => 991,
        'started_at' => 0, 'previous_state' => 'critical', 'high' => 0, 'low' => 1,
    ]);
    check(($evalCrit09['factor'] ?? 0) == 0.9 && ($evalCrit09['state'] ?? '') === 'bad' && ($evalCrit09['state'] ?? '') !== 'ok', 't454 0.9 twice cannot jump critical to ok');
    $evalWarnNoise = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 10, 'artifact_mtime' => 991,
        'started_at' => 0, 'previous_state' => 'warn', 'high' => 0, 'low' => 0,
    ]);
    check(($evalWarnNoise['factor'] ?? 0) == 0.9 && ($evalWarnNoise['state'] ?? '') === 'warn' && ($evalWarnNoise['low'] ?? 0) === 0, 't454 warn noise at 0.9 stays warn');
    $evalWarnDown = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 10, 'artifact_mtime' => 993,
        'started_at' => 0, 'previous_state' => 'warn', 'high' => 0, 'low' => 1,
    ]);
    check(($evalWarnDown['factor'] ?? 0) == 0.7 && ($evalWarnDown['state'] ?? '') === 'ok' && ($evalWarnDown['recovered'] ?? false) === true, 't454 warn recovers below 0.8');
    $evalGrace = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => 990,
        'started_at' => 998, 'previous_state' => 'ok', 'high' => 0, 'low' => 0,
    ]);
    check(($evalGrace['state'] ?? '') === 'unknown' && ($evalGrace['grace'] ?? false) === true, 't426 cold start grace');
    $evalNoData = \Streaming\Kernel\QualityEvaluator::evaluate([
        'kind' => 'hls', 'now' => 1000, 'segment_duration' => 2, 'artifact_mtime' => null,
        'started_at' => 0, 'previous_state' => 'ok',
    ]);
    check(($evalNoData['state'] ?? '') === 'unknown', 't426 no artifact is unknown');

    // T4-26：任务质量字段与样本/聚合写入。
    $store->updateTask('health:main', ['segment_duration' => 2, 'quality_state' => null]);
    for ($i = 0; $i < 3; $i++) {
        $healthEngine->sample(true);
    }
    $healthTask = $store->getTask('health:main');
    check(in_array((string)($healthTask['quality_state'] ?? ''), ['warn', 'bad', 'critical'], true), 't426 quality state escalated');
    $healthSample = $store->latestHealth('health');
    check(($healthSample['metric'] ?? '') === 'segment-lag' && $healthSample['factor'] !== null, 't426 sample carries metric/factor');
    $aggregates = $store->healthAggregates('health', 60, time() - 3600);
    check($aggregates !== [] && (float)($aggregates[0]['max_factor'] ?? 0) > 1.0, 't428 1m aggregate written');
    check($store->pruneHealthAggregates(1) >= 0, 't428 aggregate prune runs');

    // T4-29：故障快照抓首尾并保留日志路径。
    $incidentLog = $tmp . '/incident.log';
    $incidentLines = [];
    for ($i = 0; $i < 260; $i++) {
        $incidentLines[] = 'line ' . $i;
    }
    file_put_contents($incidentLog, implode("\n", $incidentLines) . "\n");
    $incidentStore = StateStore::open($tmp . '/incident-state.sqlite');
    $incidentStore->upsertTask('inc:main', 'inc', 'main', 'on', 'h');
    $incidentRun = $incidentStore->startRun('inc:main', 1, 4242, 4242, 0, 'boot', 'argv', $incidentLog);
    $incidentStore->finishRun($incidentRun, 'EXITED', 1, null);
    $recorder = new \Streaming\Kernel\IncidentRecorder($incidentStore);
    $incidentId = $recorder->capture('inc', ['id' => 'inc:main', 'run_id' => $incidentRun], 'task.exited', 1, null);
    $incident = $incidentStore->getIncident($incidentId);
    check(
        $incident !== null
        && str_contains((string)$incident['head'], 'line 0')
        && str_contains((string)$incident['tail'], 'line 259')
        && (int)($incident['bytes'] ?? 0) > 0,
        't429 incident head/tail snapshot'
    );
    check(count($incidentStore->listIncidents('inc', 10)) === 1, 't429 incidents listed by channel');
    check($incidentStore->pruneIncidents(2592000, 50) >= 0, 't429 incident prune runs');

    // T4-58：大日志不整读、字节语义分开、快照脱敏。
    $bigLog = $tmp . '/incident-big.log';
    $bigHandle = fopen($bigLog, 'wb');
    for ($i = 0; $i < 5000; $i++) {
        if ($i === 0) {
            $line = 'open rtsp://user:pass@10.0.0.1/live stream';
        } elseif ($i === 4999) {
            $line = 'last token=supersecret password=abc123 done';
        } else {
            $line = 'row ' . $i . ' ' . str_repeat('x', 40);
        }
        fwrite($bigHandle, $line . "\n");
    }
    fclose($bigHandle);
    $bigRun = $incidentStore->startRun('inc:main', 2, 4243, 4243, 0, 'boot', 'argv2', $bigLog);
    $bigId = $recorder->capture('inc', ['id' => 'inc:main', 'run_id' => $bigRun], 'task.exited', 1, null);
    $big = $incidentStore->getIncident($bigId);
    check($big !== null && str_contains((string)$big['head'], 'rtsp://***:***@10.0.0.1') && !str_contains((string)$big['head'], 'user:pass@'), 't458 snapshot masks url credentials');
    check(str_contains((string)$big['tail'], 'token=***') && str_contains((string)$big['tail'], 'password=***') && !str_contains((string)$big['tail'], 'supersecret'), 't458 snapshot masks key values');
    check(str_contains((string)$big['head'], 'row 1 ') && str_contains((string)$big['tail'], 'last token'), 't458 large log keeps head and tail');
    check(
        (int)$big['log_bytes'] === (int)filesize($bigLog)
        && (int)$big['snapshot_bytes'] === strlen((string)$big['head']) + strlen((string)$big['tail'])
        && (int)$big['snapshot_bytes'] < (int)$big['log_bytes'],
        't458 log_bytes vs snapshot_bytes'
    );
    $smallLog = $tmp . '/incident-small.log';
    $smallLines = [];
    for ($i = 0; $i < 50; $i++) {
        $smallLines[] = 'small-' . $i;
    }
    file_put_contents($smallLog, implode("\n", $smallLines) . "\n");
    $smallRun = $incidentStore->startRun('inc:main', 3, 4244, 4244, 0, 'boot', 'argv3', $smallLog);
    $smallId = $recorder->capture('inc', ['id' => 'inc:main', 'run_id' => $smallRun], 'task.exited', 1, null);
    $small = $incidentStore->getIncident($smallId);
    check($small !== null && (string)$small['head'] === '' && substr_count((string)$small['tail'], 'small-0') === 1 && str_contains((string)$small['tail'], 'small-49'), 't458 small log has no duplicated head/tail');
    $incidentCols = [];
    foreach ($incidentStore->pdo()->query('PRAGMA table_info(incident_logs)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $incidentCols[(string)$row['name']] = true;
    }
    check(isset($incidentCols['log_bytes'], $incidentCols['snapshot_bytes']), 't458 incident byte columns migrated');
    check(\Streaming\Kernel\IncidentRecorder::sanitize('rtsp://a:b@host/x token=abc password: xyz') === 'rtsp://***:***@host/x token=*** password=***', 't458 sanitize helper');
    $tailFive = \Streaming\Kernel\IncidentRecorder::readTailLines($bigLog, 5);
    check(count($tailFive) === 5 && str_contains((string)end($tailFive), 'last token'), 't458 tail reader returns last lines only');

    // T4-60（C3）：事件/质量样本保留期，以及不在计划内的残留任务行清理。
    $retStore = StateStore::open($tmp . '/retention.sqlite');
    $oldTs = time() - 40 * 86400;
    $newTs = time() - 3600;
    $insEvent = $retStore->pdo()->prepare(
        'INSERT INTO task_events (task_id, channel, kind, from_state, to_state, reason, detail, at) VALUES (:task, :channel, :kind, NULL, NULL, :reason, :detail, :at)'
    );
    foreach ([['ret:1', 'old-a', $oldTs], ['ret:1', 'old-b', $oldTs], ['ret:1', 'new-a', $newTs]] as [$taskId, $kind, $ts]) {
        $insEvent->execute([':task' => $taskId, ':channel' => 'ret', ':kind' => $kind, ':reason' => 'test', ':detail' => '', ':at' => $ts]);
    }
    $retStore->pruneEvents(2592000, 5000);
    check(
        (int)$retStore->pdo()->query("SELECT COUNT(*) FROM task_events WHERE kind IN ('old-a','old-b')")->fetchColumn() === 0
        && (int)$retStore->pdo()->query("SELECT COUNT(*) FROM task_events WHERE kind='new-a'")->fetchColumn() === 1,
        't460 pruneEvents drops expired keeps recent'
    );
    for ($i = 0; $i < 6; $i++) {
        $insEvent->execute([':task' => 'ret:1', ':channel' => 'ret', ':kind' => 'keep-' . $i, ':reason' => 'test', ':detail' => '', ':at' => time()]);
    }
    $retStore->pruneEvents(2592000, 2);
    check((int)$retStore->pdo()->query("SELECT COUNT(*) FROM task_events WHERE channel='ret'")->fetchColumn() === 2, 't460 pruneEvents keeps per-channel limit');
    $retStore->addQualitySample('ret', 'hls', true, []);
    $retStore->pdo()->exec('UPDATE quality_samples SET at = ' . $oldTs . " WHERE channel = 'ret'");
    $retStore->addQualitySample('ret', 'hls', true, []);
    $prunedQuality = $retStore->pruneQualitySamples(604800);
    check($prunedQuality >= 1 && (int)$retStore->pdo()->query("SELECT COUNT(*) FROM quality_samples WHERE channel='ret'")->fetchColumn() === 1, 't460 pruneQualitySamples keeps 7d window');
    $retStore->upsertTask('ret:main', 'ret', 'main', 'on', 'h');
    $retStore->deleteTask('ret:main');
    check($retStore->getTask('ret:main') === null, 't460 deleteTask removes orphan row');

    $orphanStore = StateStore::open($tmp . '/orphan.sqlite');
    $orphanSupervisor = new Supervisor($orphanStore, new ProcessBackend($tmp . '/orphanlogs', $tmp . '/orphanmedia'));
    $orphanStore->upsertChannel('orph', 'transcode', 'd', false);
    $orphanStore->setDesiredState('orph', 'off');
    $orphanStore->upsertTask('orph:preview', 'orph', 'preview', 'off', 'h');
    $orphanStore->updateTask('orph:preview', ['state' => 'STOPPED', 'pid' => null, 'run_id' => null]);
    $orphanConfig = $loader->loadString(
        "#type transcode\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/orphout\n",
        'orph', ''
    );
    $orphanPlan = $planner->plan($orphanConfig, $hookCtx);
    $orphanBudget = 0;
    $orphanSupervisor->reconcileChannel($orphanStore->getChannel('orph'), $orphanConfig, $orphanPlan, $orphanBudget);
    check($orphanStore->getTask('orph:preview') === null, 't460 orphan task row removed from plan');
    check((int)$orphanStore->pdo()->query("SELECT COUNT(*) FROM task_events WHERE channel='orph' AND kind='task.stopped'")->fetchColumn() === 0, 't460 orphan cleanup writes no task.stopped event');

    // C6：日志缺失时不落 0 字节快照，只记 incident.skipped。
    $missingRun = $incidentStore->startRun('inc:main', 4, 4245, 4245, 0, 'boot', 'argv4', $tmp . '/no-such.log');
    $missingId = $recorder->capture('inc', ['id' => 'inc:main', 'run_id' => $missingRun], 'task.exited', 1, null);
    $skipped = array_values(array_filter(
        $incidentStore->listEvents('inc', 50),
        static fn (array $e): bool => ($e['kind'] ?? '') === 'incident.skipped'
    ));
    check($missingId === 0 && $skipped !== [] && str_contains((string)($skipped[0]['detail'] ?? ''), 'log_missing'), 'c6 missing log records incident.skipped');
    check(count($incidentStore->listIncidents('inc', 10)) === 3, 'c6 missing log inserts no empty incident row');

    $logRoot = $tmp . '/logs-clean';
    @mkdir($logRoot . '/instances/ch', 0700, true);
    file_put_contents($logRoot . '/instances/ch/old.log', 'old');
    @touch($logRoot . '/instances/ch/old.log', time() - 8 * 86400);
    file_put_contents($logRoot . '/instances/ch/new.log', 'new');
    $cleaner = new \Streaming\Infrastructure\LogCleaner();
    $cleaned = $cleaner->cleanup($logRoot, 7);
    check($cleaned['deleted'] === 1 && !is_file($logRoot . '/instances/ch/old.log'), 'log cleanup');

    $previewDir = $tmp . '/preview';
    @mkdir($previewDir, 0700, true);
    file_put_contents($previewDir . '/old.jpg', 'x');
    @touch($previewDir . '/old.jpg', time() - 7200);
    $store->updateTask('test:main', [
        'output_kind' => 'preview',
        'output_target' => $previewDir,
        'preview_retention' => 60,
    ]);
    $cleanupManager = new \Streaming\Infrastructure\CleanupManager($store);
    $previewCleaned = $cleanupManager->cleanupPreviews();
    check($previewCleaned['deleted'] === 1 && !is_file($previewDir . '/old.jpg'), 'preview cleanup');

    // T3-05/T3-11：配额热清理——超 90% 删最旧切片，绝不删当前 playlist 引用与最新切片。
    $quotaDir = $tmp . '/quota-hls';
    @mkdir($quotaDir, 0700, true);
    file_put_contents($quotaDir . '/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nseg3.ts\n");
    file_put_contents($quotaDir . '/seg1.ts', str_repeat('a', 300));
    file_put_contents($quotaDir . '/seg2.ts', str_repeat('b', 300));
    file_put_contents($quotaDir . '/seg3.ts', str_repeat('c', 300));
    @touch($quotaDir . '/seg1.ts', time() - 60);
    @touch($quotaDir . '/seg2.ts', time() - 40);
    $store->upsertTask('quota:main', 'quota', 'main', 'on', 'h');
    $store->updateTask('quota:main', [
        'state' => 'RUNNING',
        'output_kind' => 'hls',
        'output_target' => $quotaDir,
        'storage_max_bytes' => 700,
    ]);
    $quotaResult = $cleanupManager->enforceQuota();
    check($quotaResult['checked'] >= 1 && $quotaResult['deleted'] >= 1, 't305 quota cleanup deletes oldest slices');
    check(is_file($quotaDir . '/playlist.m3u8') && is_file($quotaDir . '/seg3.ts'), 't305 active playlist and newest slice kept');
    check(!is_file($quotaDir . '/seg1.ts'), 't305 oldest slice removed');
    check(is_file($quotaDir . '/seg2.ts'), 't305 cleanup stops under target');
    $quotaEvents = array_column($store->listEvents(null, 200), 'kind');
    check(in_array('storage.cleaned', $quotaEvents, true), 't305 storage cleaned event');
    check(in_array('storage.emergency', $quotaEvents, true), 't305 storage emergency event');
    $store->updateTask('quota:main', ['storage_max_bytes' => 0]);

    $qualityDir = $tmp . '/quality-hls';
    @mkdir($qualityDir, 0700, true);
    file_put_contents($qualityDir . '/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nseg1.ts\n#EXTINF:2,\nseg2.ts\n");
    file_put_contents($qualityDir . '/seg1.ts', 'x');
    file_put_contents($qualityDir . '/seg2.ts', 'x');
    $fakeProbe = static function (array $argv): array {
        return [
            'code' => 0,
            'stdout' => json_encode([
                'streams' => [['codec_type' => 'video'], ['codec_type' => 'audio']],
                'packets' => [['pts_time' => '0.0'], ['pts_time' => '0.04'], ['pts_time' => '0.08']],
            ]),
            'stderr' => '',
        ];
    };
    $qualityProbe = new \Streaming\Kernel\QualityProbe('ffprobe', $fakeProbe);
    $probeResult = $qualityProbe->check($qualityDir);
    check($probeResult['ok'] === true, 'quality probe ok');
    check(count($probeResult['checks']) >= 4, 'quality checks');
    $legacyDir = $tmp . '/quality-legacy';
    @mkdir($legacyDir, 0700, true);
    file_put_contents($legacyDir . '/master.m3u8', "#EXTM3U\n#EXTINF:2,\nseg1.ts\n");
    check($qualityProbe->check($legacyDir)['ok'] === true, 'quality probe falls back to master.m3u8');

    $qualityTvlist = $tmp . '/quality-tvlist';
    @mkdir($qualityTvlist, 0700, true);
    $store->upsertChannel('q', 'transcode', 'quality-digest', true);
    $store->setDesiredState('q', 'on');
    $qualityContent = <<<TV
#type transcode
#inputs.0.url rtsp://10.0.0.21/live/1
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path {$qualityDir}
#quality.enabled true
#quality.interval 1s
TV;
    file_put_contents($qualityTvlist . '/q.tvlist', $qualityContent);
    $qmEngine = new \Streaming\Kernel\QualityEngine($store, $qualityProbe, new ConfigLoader(), $qualityTvlist);
    $qmResult = $qmEngine->checkAll();
    check($qmResult['checked'] === 1 && $qmResult['failed'] === 0, 'quality engine check');
    check($store->latestQuality('q') !== null, 'quality sample stored');

    // 冷启动：playlist 还没有任何切片时不应检查，也不应产生失败样本。
    $notReadyDir = $tmp . '/quality-notready';
    @mkdir($notReadyDir, 0700, true);
    file_put_contents($notReadyDir . '/playlist.m3u8', "#EXTM3U\n");
    $store->upsertChannel('q2', 'transcode', 'quality-digest-2', true);
    $store->setDesiredState('q2', 'on');
    $notReadyContent = <<<TV
#type transcode
#inputs.0.url rtsp://10.0.0.21/live/2
#outputs.0.type hls
#outputs.0.profile h264-720
#outputs.0.path {$notReadyDir}
#quality.enabled true
#quality.interval 1s
TV;
    // 用只含 q2 的独立目录与独立引擎，避免同目录 q 因 1s 间隔被再次检查而让断言抖动。
    $notReadyTvlist = $tmp . '/quality-notready-tvlist';
    @mkdir($notReadyTvlist, 0700, true);
    file_put_contents($notReadyTvlist . '/q2.tvlist', $notReadyContent);
    $nrEngine = new \Streaming\Kernel\QualityEngine($store, $qualityProbe, new ConfigLoader(), $notReadyTvlist);
    $nrResult = $nrEngine->checkAll();
    check($nrResult['checked'] === 0 && $store->latestQuality('q2') === null, 'quality skip before segments');

    $alertEvaluator = new \Streaming\Kernel\AlertEvaluator($store, []);
    $alertRules = static function (array $alerts): array {
        return array_map(static fn (array $alert): string => $alert['rule'] . ':' . $alert['target'], $alerts);
    };

    $store->setObservedState('test', 'FAILED');
    check(in_array('channel.failed:test', $alertRules($alertEvaluator->evaluate()), true), 'alert channel failed');

    $store->setObservedState('test', 'DEGRADED');
    check(in_array('channel.degraded:test', $alertRules($alertEvaluator->evaluate()), true), 'alert channel degraded');

    $store->addQualitySample('q', 'hls', false, [], 'bad stream');
    check(in_array('quality.failed:q', $alertRules($alertEvaluator->evaluate()), true), 'alert quality failed');

    $alertStore = StateStore::open($tmp . '/alert-state.sqlite');
    $offlineAlerts = (new \Streaming\Kernel\AlertEvaluator($alertStore, []))->evaluate();
    check(count($offlineAlerts) === 1 && $offlineAlerts[0]['rule'] === 'daemon.offline', 'alert daemon offline');

    // 阶段1：用户名+密码登录凭据库。口令只存哈希，不落明文。
    $userFile = $tmp . '/state/admin-user.json';
    $users = new \Streaming\Http\AdminUserStore($userFile);
    check(!$users->exists(), 'admin user store initially absent');
    check($users->init('admin', 's3cret-pass'), 'admin user init');
    check($users->exists() && $users->verify('admin', 's3cret-pass'), 'admin password verify');
    check(!$users->verify('admin', 'wrong-pass') && !$users->verify('nobody', 's3cret-pass'), 'admin wrong password rejected');
    $userRaw = (string)file_get_contents($userFile);
    check(!str_contains($userRaw, 's3cret-pass') && str_contains($userRaw, 'password_hash'), 'admin password hashed only');
    $versionBefore = $users->authVersion();
    $versionAfter = $users->changePassword('new-s3cret-pass');
    check($versionAfter === $versionBefore + 1 && !$users->verify('admin', 's3cret-pass'), 'admin passwd invalidates old session version');
    check($users->verify('admin', 'new-s3cret-pass'), 'admin new password works');
    check(!$users->init('other', 'another-pass'), 'admin user init refuses overwrite without force');
    // config.paths.state 是 SQLite 文件路径，凭据必须放在其同目录，不能拼到 .sqlite 之下。
    $authPath = \Streaming\Http\HttpKernel::adminUserPath(['paths' => ['state' => $tmp . '/state/transcoder.sqlite']]);
    check($authPath === $tmp . '/state/admin-user.json', 'admin user path next to sqlite');
    check(is_file($authPath), 'admin user path resolves existing file');

    $viewCtx = ['csrf' => 'csrf', 'user' => 'admin', 'online' => true];

    // 阶段3：desired×observed 组合语义（对齐原型 comboInfo）。
    check(\Streaming\Http\View::comboInfo('off', 'stopped')['text'] === '已停止', 'stage3 combo off/stopped');
    check(\Streaming\Http\View::comboInfo('on', 'stopped', 0)['text'] === '等待启动', 'stage3 combo on/stopped no attempts');
    check(\Streaming\Http\View::comboInfo('on', 'stopped', 2)['text'] === '等待重试', 'stage3 combo on/stopped with attempts');
    check(\Streaming\Http\View::comboInfo('on', 'backoff')['text'] === '等待重试', 'stage3 combo backoff');
    check(\Streaming\Http\View::comboInfo('on', 'quarantined')['cls'] === 'bad', 'stage3 combo quarantined');
    check(\Streaming\Http\View::comboInfo('on', 'running')['text'] === '运行中', 'stage3 combo running');

    $wizardHtml = \Streaming\Http\View::newChannel($viewCtx + ['advanced' => true]);
    check(str_contains($wizardHtml, 'wizard-pane') && str_contains($wizardHtml, 'data-pane="3"'), 'stage3 wizard panes');
    check(str_contains($wizardHtml, 'data-wizard="next"') && str_contains($wizardHtml, '预检'), 'stage3 wizard nav and dry-run');
    check(str_contains($wizardHtml, 'tools-card') && str_contains($wizardHtml, 'tool-probe-target'), 't438 tools panel in wizard');

    $kernel = new \Streaming\Http\HttpKernel(
        $controlConfig, $store, $engine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19999'), $context, null, null
    );

    // T4-59：日志页尾部读取 + 凭据掩码（下载走同一个 sanitize）。
    $uiLogDir = $tmp . '/logs/instances/uiinc';
    @mkdir($uiLogDir, 0777, true);
    file_put_contents($uiLogDir . '/ffmpeg.log', "ffmpeg open rtsp://alice:secret@10.0.0.9/live token=abc\n");
    $logsMethod = new ReflectionMethod($kernel, 'logsPayload');
    $uiLogs = $logsMethod->invoke($kernel, 'uiinc');
    $uiLogText = implode("\n", $uiLogs[0]['lines'] ?? []);
    check(str_contains($uiLogText, 'rtsp://***:***@10.0.0.9') && !str_contains($uiLogText, 'alice:secret@'), 't459 logs payload masks credentials');
    check(str_contains($uiLogText, 'token=***') && !str_contains($uiLogText, 'token=abc'), 't459 logs payload masks token keys');

    // T4-50b：API token 不能有可预测的默认值；生产未配置时拒绝鉴权，开发模式才兜底 dev-token。
    $missingTokenFile = $tmp . '/no-api-token.txt';
    $devToken = \Streaming\Kernel\ApiToken::resolve($root, 'dev', '', $missingTokenFile);
    check($devToken['token'] === 'dev-token' && $devToken['source'] === 'dev', 't450b dev mode token fallback');
    $prodToken = \Streaming\Kernel\ApiToken::resolve($root, 'production', '', $missingTokenFile);
    check($prodToken['token'] === '' && $prodToken['source'] === 'missing', 't450b production has no default token');
    $tokenFile = $tmp . '/api-token.txt';
    file_put_contents($tokenFile, "random-token-1234\n");
    $fileToken = \Streaming\Kernel\ApiToken::resolve($root, 'production', '', $tokenFile);
    check($fileToken['token'] === 'random-token-1234' && $fileToken['source'] === 'file', 't450b installed token file wins over missing');
    $envToken = \Streaming\Kernel\ApiToken::resolve($root, 'production', 'env-token-123456', $tokenFile);
    check($envToken['token'] === 'env-token-123456' && $envToken['source'] === 'env', 't450b env token wins');
    $shortToken = \Streaming\Kernel\ApiToken::resolve($root, 'production', 'short');
    check($shortToken['token'] === '' && $shortToken['source'] === 'invalid', 't450b short token fails closed');

    // T4-50b：后台轮换令牌——48 位十六进制、原子落盘 0600、旧值立即被新值取代。
    $rotateFile = $tmp . '/rotate/api-token.txt';
    $newApiToken = \Streaming\Kernel\ApiToken::rotate($rotateFile);
    check(preg_match('/^[0-9a-f]{48}$/', $newApiToken) === 1, 't450b token rotate format');
    check(trim((string)file_get_contents($rotateFile)) === $newApiToken, 't450b token rotate written');
    if (DIRECTORY_SEPARATOR === '/') {
        check((fileperms($rotateFile) & 0777) === 0600, 't450b token rotate mode 0600');
    }
    $rotatedResolve = \Streaming\Kernel\ApiToken::resolve('/nonexistent-root', 'production', '', $rotateFile);
    check($rotatedResolve['token'] === $newApiToken && $rotatedResolve['source'] === 'file', 't450b rotated token resolved');

    $noTokenConfig = $controlConfig;
    $noTokenConfig['api']['token'] = '';
    $noTokenKernel = new \Streaming\Http\HttpKernel(
        $noTokenConfig, $store, $engine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19999'), $context, null, null
    );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer dev-token';
    $authorize = new ReflectionMethod($noTokenKernel, 'authorize');
    check($authorize->invoke($noTokenKernel, false) === false, 't450b empty token rejects bearer');
    $devConfig = $controlConfig;
    $devConfig['api']['token'] = 'dev-token';
    $devKernel = new \Streaming\Http\HttpKernel(
        $devConfig, $store, $engine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19999'), $context, null, null
    );
    check($authorize->invoke($devKernel, false) === true, 't450b configured token accepts bearer');
    unset($_SERVER['HTTP_AUTHORIZATION']);

    $diffMethod = new ReflectionMethod($kernel, 'configDiff');
    file_put_contents($tmp . '/tvlist/diff-test.tvlist', "#type transcode\n#enabled false\n#inputs.0.url rtsp://old\n");
    $diff = $diffMethod->invoke($kernel, 'diff-test', "#type transcode\n#enabled true\n#inputs.0.url rtsp://new\n#outputs.0.type hls\n");
    $byField = [];
    foreach ($diff as $item) {
        $byField[$item['field']] = $item['change'];
    }
    check(($byField['enabled'] ?? '') === 'modified', 'stage3 diff modified');
    check(($byField['inputs.0.url'] ?? '') === 'modified', 'stage3 diff field modified');
    check(($byField['outputs.0.type'] ?? '') === 'added', 'stage3 diff added');
    check(count(array_filter($diff, static fn (array $d): bool => $d['change'] === 'removed')) === 0, 'stage3 diff no removed');

    // 阶段3 补充：编辑频道共用向导，字段从 tvlist 回填。
    $editRaw = "#type transcode\n#enabled true\n#inputs.0.url rtsp://10.0.0.9/edit\n#outputs.0.name hls-edit\n#outputs.0.type hls\n#outputs.0.profile h264-720@1\n#outputs.0.path /tmp/tva/edit\n";
    $editHtml = \Streaming\Http\View::editChannel('edit-ch', ['raw' => $editRaw, 'digest' => 'abc123'], $viewCtx);
    check(str_contains($editHtml, '编辑频道向导'), 'stage3 edit wizard title');
    check(str_contains($editHtml, '"url":"rtsp:\/\/10.0.0.9\/edit"') || str_contains($editHtml, 'rtsp://10.0.0.9/edit'), 'stage3 edit wizard source filled');
    check(str_contains($editHtml, '"name":"hls-edit"'), 'stage3 edit wizard output filled');
    check(str_contains($editHtml, 'data-mode="edit"') && str_contains($editHtml, 'value="abc123"'), 'stage3 edit wizard digest');
    check(str_contains($editHtml, 'data-action="config-save"'), 'stage3 edit wizard save action');
    check(str_contains($editHtml, 'modal-root'), 'stage3 modal root present');
    check(str_contains($editHtml, 'wiz-inputs') && str_contains($editHtml, 'wiz-outputs') && str_contains($editHtml, 'wiz-merge-preview'), 'stage3 wizard multi containers');

    // 多输入/多输出：编辑页从 tvlist 回填两个输入、两个输出。
    $multiRaw = "#type transcode\n#inputs.0.url rtsp://a\n#inputs.1.url udp://b\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path /tmp/a\n#outputs.1.name rtmp\n#outputs.1.type rtmp\n#outputs.1.profile h264-720\n#outputs.1.url rtmp://127.0.0.1/live\n";
    $multiHtml = \Streaming\Http\View::editChannel('multi-ch', ['raw' => $multiRaw, 'digest' => 'd'], $viewCtx);
    check(str_contains($multiHtml, 'rtsp://a') && str_contains($multiHtml, 'udp://b'), 'stage3 multi inputs filled');
    check(str_contains($multiHtml, '"name":"hls"') && str_contains($multiHtml, '"name":"rtmp"'), 'stage3 multi outputs filled');

    // 409 冲突响应必须带字段级 diff（三列差异弹窗的数据来源）。
    $enrich = new ReflectionMethod($kernel, 'enrichConfigConflict');
    $conflictResp = $enrich->invoke($kernel, 'diff-test',
        "#type transcode\n#enabled true\n#inputs.0.url rtsp://new\n#outputs.0.type hls\n",
        'deadbeef', ['ok' => false, 'code' => 'config.conflict', 'status' => 409]);
    check(($conflictResp['code'] ?? '') === 'config.conflict' && is_array($conflictResp['diff'] ?? null) && count($conflictResp['diff']) >= 2, 'stage3 conflict carries diff');
    check(($conflictResp['submitted_digest'] ?? '') === 'deadbeef', 'stage3 conflict carries submitted digest');
    $plainResp = $enrich->invoke($kernel, 'diff-test', "#type transcode\n", '', ['ok' => false, 'code' => 'config.invalid']);
    check(!isset($plainResp['diff']), 'stage3 non-conflict not enriched');

    // 阶段4：驱动列表与 Schema 端点。
    $driversMethod = new ReflectionMethod($kernel, 'driversPayload');
    $drivers = $driversMethod->invoke($kernel);
    check(is_array($drivers) && count($drivers) >= 1 && ($drivers[0]['key'] ?? '') !== '', 'stage4 drivers payload');
    check(($drivers[0]['type'] ?? '') === 'transcode', 'stage4 drivers includes transcode');

    $schemaMethod = new ReflectionMethod($kernel, 'schemaPayload');
    $schema = $schemaMethod->invoke($kernel, 'transcode');
    check(($schema['driver'] ?? '') === 'transcode', 'stage4 schema driver');
    check(is_array($schema['groups'] ?? null) && isset($schema['groups']['input'], $schema['groups']['output']), 'stage4 schema groups');
    check(array_key_exists('enabled', $schema['defaults']['quality'] ?? []), 'stage4 schema defaults nested');
    $fieldPaths = array_column($schema['fields'], 'path');
    check(in_array('inputs', $fieldPaths, true) && in_array('outputs', $fieldPaths, true), 'stage4 schema field list built');
    $unknownThrown = false;
    try {
        $schemaMethod->invoke($kernel, 'no-such-driver');
    } catch (\Throwable $e) {
        $unknownThrown = true;
    }
    check($unknownThrown, 'stage4 schema unknown driver rejected');

    // T4-40：编码参数页数据带编码器目录（友好名 + 三态 + 码控选项）。
    $profilesPayload = (new ReflectionMethod($kernel, 'profilesData'))->invoke($kernel);
    $profileCatalog = $profilesPayload['catalog'] ?? [];
    check(count($profileCatalog['videoEncoders'] ?? []) >= 10 && count($profileCatalog['audioEncoders'] ?? []) >= 5, 't440 profiles catalog encoders');
    check(count($profileCatalog['vendors'] ?? []) >= 7 && count($profileCatalog['rateControls'] ?? []) === 5, 't440 profiles catalog vendors/rate controls');
    $firstVendorLabel = (string)($profileCatalog['vendors'][0]['label'] ?? '');
    check(str_contains($firstVendorLabel, 'CPU'), 't440 catalog vendor friendly name');
    check(isset($profilesPayload['profiles'][0]['video']['rateControl']) && isset($profilesPayload['profiles'][0]['audio']['layout']), 't440 profile detail fields exposed');

    // 阶段5：编码参数写 API（控制面 action），使用临时编码参数目录隔离。
    @mkdir($tmp . '/encoding-params', 0700, true);
    $profControlConfig = $controlConfig;
    $profControlConfig['paths']['encoding_params'] = $tmp . '/encoding-params';
    $profContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: $profControlConfig['paths'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $profEngine = new \Streaming\Kernel\ReconcileEngine(
        store: $store,
        loader: new ConfigLoader(),
        planner: $planner,
        preflight: new PreflightRunner(),
        supervisor: $supervisor,
        context: $profContext,
        tvlistDir: $tmp . '/tvlist',
        skipPreflight: true,
    );
    $profServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19997', $store, $profEngine, $supervisor, $profContext, $profControlConfig,
        null, null
    );

    $profPayload = [
        'video' => ['codec' => 'libx264', 'preset' => 'veryfast', 'bitrate' => '1000k', 'resolution' => '640x360', 'fps' => 25],
        'audio' => ['codec' => 'aac', 'bitrate' => '64k'],
    ];
    $created = $profServer->handle([
        'request_id' => 'req-prof-1', 'actor' => 'test', 'action' => 'profile.create',
        'payload' => ['name' => 'test-prof', 'profile' => $profPayload],
    ]);
    check(($created['ok'] ?? false) === true && ($created['data']['version'] ?? 0) === 1, 'stage5 profile create');
    check(is_file($tmp . '/encoding-params/test-prof/v1.json'), 'stage5 profile file written');
    check(glob($tmp . '/encoding-params/test-prof/v1.json.staging-*') === [], 'stage5 profile no staging residue');

    $dup = $profServer->handle([
        'request_id' => 'req-prof-2', 'actor' => 'test', 'action' => 'profile.create',
        'payload' => ['name' => 'test-prof', 'profile' => $profPayload],
    ]);
    check(($dup['code'] ?? '') === 'profile.exists' && ($dup['status'] ?? 0) === 409, 'stage5 profile duplicate rejected');

    $versioned = $profServer->handle([
        'request_id' => 'req-prof-3', 'actor' => 'test', 'action' => 'profile.version',
        'payload' => ['name' => 'test-prof', 'profile' => $profPayload],
    ]);
    check(($versioned['data']['version'] ?? 0) === 2 && ($versioned['data']['reference'] ?? '') === 'test-prof@2', 'stage5 profile new version');
    check(is_file($tmp . '/encoding-params/test-prof/v2.json') && is_file($tmp . '/encoding-params/test-prof/v1.json'), 'stage5 old version immutable');

    // 建一个引用该参数的频道，验证引用被钉住、删除被拒。
    $profSave = $profServer->handle([
        'request_id' => 'req-prof-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'prof-ch', 'raw' => "#type transcode\n#enabled false\n#inputs.0.url rtsp://x\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile test-prof@2\n#outputs.0.path {$tmp}/prof-out\n", 'if_digest' => ''],
    ]);
    check(($profSave['ok'] ?? false) === true, 'stage5 profile channel config saved');

    $assign = $profServer->handle([
        'request_id' => 'req-prof-assign', 'actor' => 'test', 'action' => 'profile.assign',
        'payload' => ['channel' => 'prof-ch', 'output' => 'hls', 'profile' => 'test-prof@2'],
    ]);
    check(($assign['ok'] ?? false) === true, 'stage5 profile assign ok');

    // T4-42：批量切换版本（全部频道）。
    $profSave2 = $profServer->handle([
        'request_id' => 'req-prof-save2', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'prof-ch2', 'raw' => "#type transcode\n#enabled false\n#inputs.0.url rtsp://y\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile test-prof@1\n#outputs.0.path {$tmp}/prof-out2\n", 'if_digest' => ''],
    ]);
    check(($profSave2['ok'] ?? false) === true, 't442 second channel saved');
    $bulk = $profServer->handle([
        'request_id' => 'req-prof-assign-all', 'actor' => 'test', 'action' => 'profile.assign',
        'payload' => ['channel' => 'all', 'output' => 'all', 'profile' => 'test-prof@2'],
    ]);
    check(($bulk['ok'] ?? false) === true && ($bulk['data']['updated'] ?? 0) === 2, 't442 assign all updates every reference');
    check(count($bulk['data']['results'] ?? []) === 2 && ($bulk['data']['failed'] ?? -1) === 0, 't442 assign all per-channel results');
    check(str_contains((string)file_get_contents($tmp . '/tvlist/prof-ch2.tvlist'), 'test-prof@2'), 't442 second channel pinned to new version');
    $bulkLegacy = $profServer->handle([
        'request_id' => 'req-prof-assign-all-legacy', 'actor' => 'test', 'action' => 'profile.assign',
        'payload' => ['all' => true, 'from' => 'test-prof@1', 'to' => 'test-prof@2'],
    ]);
    check(($bulkLegacy['ok'] ?? false) === true && ($bulkLegacy['data']['profile'] ?? '') === 'test-prof@2', 't442 legacy from/to assign payload');

    // 部分失败：坏配置的频道失败，已成功的频道保持新版本（不回滚）。
    file_put_contents($tmp . '/tvlist/prof-bad.tvlist', "#type transcode\n#inputs.0.url rtsp://z\n#outputs.0.name hls\n#outputs.0.type nonsense\n#outputs.0.profile test-prof@1\n");
    $bulkPartial = $profServer->handle([
        'request_id' => 'req-prof-assign-all2', 'actor' => 'test', 'action' => 'profile.assign',
        'payload' => ['channel' => 'all', 'output' => 'all', 'profile' => 'test-prof@2'],
    ]);
    check(($bulkPartial['ok'] ?? false) === true && ($bulkPartial['data']['failed'] ?? 0) === 1, 't442 partial failure reported');
    $failedRow = null;
    foreach ($bulkPartial['data']['results'] ?? [] as $row) {
        if (($row['ok'] ?? true) === false) {
            $failedRow = $row;
        }
    }
    check($failedRow !== null && ($failedRow['channel'] ?? '') === 'prof-bad' && ($failedRow['message'] ?? '') !== '', 't442 failed channel has reason');
    check(str_contains((string)file_get_contents($tmp . '/tvlist/prof-ch.tvlist'), 'test-prof@2'), 't442 successful channels kept after partial failure');
    @unlink($tmp . '/tvlist/prof-bad.tvlist');

    $delRef = $profServer->handle([
        'request_id' => 'req-prof-del-ref', 'actor' => 'test', 'action' => 'profile.delete',
        'payload' => ['name' => 'test-prof'],
    ]);
    check(($delRef['code'] ?? '') === 'profile.in_use' && ($delRef['status'] ?? 0) === 409, 'stage5 referenced profile delete rejected');

    $delV1 = $profServer->handle([
        'request_id' => 'req-prof-del-v1', 'actor' => 'test', 'action' => 'profile.delete',
        'payload' => ['name' => 'test-prof', 'version' => 1],
    ]);
    check(($delV1['ok'] ?? false) === true && !is_file($tmp . '/encoding-params/test-prof/v1.json'), 'stage5 unused version deleted');
    $delV2 = $profServer->handle([
        'request_id' => 'req-prof-del-v2', 'actor' => 'test', 'action' => 'profile.delete',
        'payload' => ['name' => 'test-prof', 'version' => 2],
    ]);
    check(($delV2['code'] ?? '') === 'profile.in_use', 'stage5 pinned version delete rejected');

    // 阶段6：主机资源采样（纯解析 + 伪造 /proc）。
    $cpuStat = "cpu  100 0 50 800 50 0 0 0 0 0\ncpu0 50 0 25 400 25 0 0 0 0 0\ncpu1 50 0 25 400 25 0 0 0 0 0\n";
    $cpuParsed = \Streaming\Kernel\HostSampler::parseCpuStat($cpuStat);
    check($cpuParsed['total'] === 1000 && $cpuParsed['idle'] === 850, 'stage6 cpu parse');
    $memParsed = \Streaming\Kernel\HostSampler::parseMeminfo("MemTotal: 1000 kB\nMemAvailable: 400 kB\n");
    check($memParsed['total'] === 1024000 && $memParsed['available'] === 409600, 'stage6 mem parse');
    $netParsed = \Streaming\Kernel\HostSampler::parseNetDev("Inter-|   Receive\n face |bytes\n    lo: 100 0 0 0 0 0 0 0 200 0 0 0 0 0 0 0\n");
    check($netParsed['rx'] === 100 && $netParsed['tx'] === 200, 'stage6 net parse');

    $fakeProc = $tmp . '/proc';
    @mkdir($fakeProc . '/net', 0700, true);
    file_put_contents($fakeProc . '/stat', $cpuStat);
    file_put_contents($fakeProc . '/meminfo', "MemTotal: 2000 kB\nMemAvailable: 1000 kB\n");
    file_put_contents($fakeProc . '/net/dev', "Inter-|   Receive\n face |bytes\n    lo: 100 0 0 0 0 0 0 0 200 0 0 0 0 0 0 0\n");
    $fakeSampler = new \Streaming\Kernel\HostSampler($fakeProc, 'no-such-gpu-tool', 1000);
    $sampled = $fakeSampler->sample();
    check(($sampled['cpu']['available'] ?? false) === true && ($sampled['cpu']['percent'] ?? -1) === 0.0, 'stage6 cpu available from proc');
    check(($sampled['memory']['used_percent'] ?? -1) === 50.0, 'stage6 memory percent');
    check(($sampled['network']['available'] ?? false) === true, 'stage6 network available from proc');
    check(($sampled['gpu']['available'] ?? true) === false && ($sampled['gpu']['reason'] ?? '') !== '', 'stage6 gpu unavailable graceful');
    check(($sampled['disk']['available'] ?? false) === true, 'stage6 disk available');
    $missingProc = new \Streaming\Kernel\HostSampler($tmp . '/no-proc', 'no-such-gpu-tool', 1000);
    $missing = $missingProc->sample();
    check(($missing['cpu']['available'] ?? true) === false && ($missing['memory']['available'] ?? true) === false, 'stage6 proc missing degrades');

    // 阶段7：运行设置保存（白名单 + 范围校验 + 原子写）。
    @mkdir($tmp . '/settings-config', 0700, true);
    $setControlConfig = $controlConfig;
    $setControlConfig['paths']['config'] = $tmp . '/settings-config';
    // 发布下发在测试里用假同步，不碰真实 Caddy；真实流程由 PublishAccessSync 用例覆盖。
    $syncCalls = [];
    $fakePublishSync = static function (array $entries, bool $selfTest) use (&$syncCalls): array {
        $syncCalls[] = ['entries' => count($entries), 'self_test' => $selfTest];
        return [
            'applied' => true,
            'mode' => 'access_filter',
            'groups' => count($entries),
            'site' => '/tmp/fake-site.caddy',
            'rules' => [],
            'backup' => '',
            'groups_detail' => [],
        ];
    };
    $setServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19996', $store, $engine, $supervisor, $context, $setControlConfig, $fakePublishSync,
        null
    );
    // ===== W80/T4-87/T4-88：服务访问缺省路径、存储根映射、额外前缀与自定义输出目录 =====
    $cTmp = $tmp . '/w80';
    @mkdir($cTmp . '/config', 0700, true);
    @mkdir($cTmp . '/tvlist', 0700, true);
    @mkdir($cTmp . '/media/hls', 0700, true);
    @mkdir($cTmp . '/custom', 0700, true);
    $cServiceRoot = 'tva-c-' . bin2hex(random_bytes(4));
    $cCfg = $controlConfig;
    $cCfg['paths']['config'] = $cTmp . '/config';
    $cCfg['paths']['tvlist'] = $cTmp . '/tvlist';
    $cCfg['paths']['media'] = $cTmp . '/media';
    $cCfg['storage'] = ['tmpfs' => ['serviceRoot' => $cServiceRoot, 'preferMount' => ''], 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1];
    $cLinux = DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm') && is_writable('/dev/shm') && \Streaming\Infrastructure\StorageGuard::isTmpfs('/dev/shm') === true;
    $cMemId = \Streaming\Kernel\ChannelId::derive('pubm', static fn (string $c): bool => false);
    $cDiskId = \Streaming\Kernel\ChannelId::derive('pubd', static fn (string $c): bool => false);
    $cCustomId = \Streaming\Kernel\ChannelId::derive('pubc', static fn (string $c): bool => false);
    $cBase = "#type transcode\n#enabled false\n#inputs.0.url /tmp/x\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n";
    file_put_contents($cTmp . '/tvlist/pubm.tvlist', $cBase . ($cLinux
        ? "#outputs.0.storage.mode memory\n#outputs.0.storage.mount /dev/shm\n#outputs.0.storage.root /dev/shm/{$cServiceRoot}/{$cMemId}\n#storage.maxBytes 1048576\n"
        : "#outputs.0.storage.mode disk\n#outputs.0.path {$cTmp}/media/hls/{$cMemId}\n"));
    file_put_contents($cTmp . '/tvlist/pubd.tvlist', $cBase . "#outputs.0.storage.mode disk\n#outputs.0.path {$cTmp}/media/hls/{$cDiskId}\n");
    file_put_contents($cTmp . '/tvlist/pubc.tvlist', $cBase . "#outputs.0.storage.mode disk\n#outputs.0.path {$cTmp}/custom/{$cCustomId}\n");
    $cCaptured = [];
    $cSync = static function (array $entries, bool $selfTest) use (&$cCaptured): array {
        $cCaptured = $entries;
        return ['applied' => true, 'mode' => 'access_filter', 'groups' => count($entries), 'site' => '/tmp/fake-site.caddy', 'rules' => [], 'backup' => '', 'groups_detail' => []];
    };
    $cServer = new \Streaming\Control\ControlServer('tcp://127.0.0.1:19993', $store, $engine, $supervisor, $context, $cCfg, $cSync, null);
    $cReq = static fn (string $action, array $payload = []): array => $cServer->handle(['request_id' => 'req-' . bin2hex(random_bytes(3)), 'actor' => 'test', 'action' => $action, 'payload' => $payload]);
    $cGet = $cReq('publish.settings', ['channelId' => $cMemId]);
    $cSettings = $cGet['data']['settings'] ?? [];
    $cDigest = (string)($cGet['data']['digest'] ?? '');
    check(
        ($cGet['ok'] ?? false) === true && ($cSettings['defaultPath'] ?? '') === '/' && ($cSettings['root'] ?? '') === 'auto'
            && ($cSettings['aliases'] ?? null) === [] && $cDigest !== ''
            && in_array('/' . $cMemId . '/playlist.m3u8', array_column((array)($cGet['data']['examples'] ?? []), 'url'), true)
            && in_array('/' . $cDiskId . '/playlist.m3u8', array_column((array)($cGet['data']['channels']['pubd']['outputs'][0]['urls'] ?? []), 'url'), true) === false,
        't487 publish settings defaults/auto URLs',
        json_encode($cGet['data'] ?? $cGet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    if ($cLinux) {
        check(
            in_array('/' . $cMemId . '/playlist.m3u8', (array)($cGet['data']['channels']['pubm']['urls'] ?? []), true)
                && in_array('/' . $cDiskId . '/playlist.m3u8', (array)($cGet['data']['channels']['pubd']['urls'] ?? []), true)
                && ($cGet['data']['channels']['pubc']['custom'] ?? false) === true
                && str_contains((string)($cGet['data']['channels']['pubc']['note'] ?? ''), '自定义输出目录'),
            't487 auto mapping exposes memory+disk and marks custom outside root'
        );
    } else {
        check(true, 't487 auto mapping memory channel skipped on non-tmpfs platform');
    }
    // preview=true 只返回受影响列表，不保存/不应用。
    $cCaptured = [];
    $cPreview = $cReq('publish.settings.save', ['defaultPath' => '/live', 'root' => 'auto', 'aliases' => [], 'if_digest' => $cDigest, 'preview' => true]);
    $cAffected = (array)($cPreview['data']['affected'] ?? []);
    $cAffPubm = null;
    foreach ($cAffected as $cAff) {
        if (is_array($cAff) && ($cAff['channel'] ?? '') === 'pubm') {
            $cAffPubm = $cAff;
        }
    }
    check(
        ($cPreview['ok'] ?? false) === true && $cCaptured === [] && ($cPreview['data']['preview'] ?? false) === true
            && $cAffPubm !== null && in_array('/' . $cMemId . '/playlist.m3u8', (array)$cAffPubm['old_urls'], true)
            && in_array('/live/' . $cMemId . '/playlist.m3u8', (array)$cAffPubm['new_urls'], true),
        't487 publish settings preview returns affected old/new URLs without applying',
        json_encode($cPreview['data'] ?? $cPreview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $cBadDigest = $cReq('publish.settings.save', ['defaultPath' => '/live', 'if_digest' => 'wrong']);
    check(($cBadDigest['status'] ?? 0) === 409 && ($cBadDigest['code'] ?? '') === 'publish.conflict', 't487 publish settings wrong if_digest 409');
    foreach ([
        ['/admin', 'auto', '保留名'],
        ['/Live', 'auto', '大写'],
        ['/a//b', 'auto', '空段'],
        ['/../x', 'auto', '..'],
    ] as $cCase) {
        $cBad = $cReq('publish.settings.save', ['defaultPath' => $cCase[0], 'root' => 'auto', 'if_digest' => $cDigest]);
        check(
            ($cBad['status'] ?? 0) === 422 && ($cBad['code'] ?? '') === 'publish.invalid' && str_contains((string)($cBad['message'] ?? ''), 'publish.defaultPath'),
            't487 publish invalid prefix ' . $cCase[2],
            json_encode($cBad, JSON_UNESCAPED_UNICODE)
        );
    }
    foreach ([
        [['root' => 'relative/dir'], 'publish.root'],
        [['root' => $cTmp . '/no-such-root'], 'publish.root'],
        [['aliases' => [['prefix' => '/live', 'root' => 'auto'], ['prefix' => '/live', 'root' => 'auto']]], 'publish.aliases'],
        [['aliases' => [['prefix' => '/live/a', 'root' => 'auto'], ['prefix' => '/live', 'root' => 'auto']]], 'publish.aliases'],
        [['defaultPath' => '/live', 'aliases' => [['prefix' => '/live/sub', 'root' => 'auto']]], 'publish.aliases'],
        [['defaultPath' => '/a/b', 'aliases' => [['prefix' => '/a', 'root' => 'auto']]], 'publish.aliases'],
    ] as $cCase) {
        $cBad = $cReq('publish.settings.save', $cCase[0] + ['if_digest' => $cDigest]);
        check(
            ($cBad['status'] ?? 0) === 422 && ($cBad['code'] ?? '') === 'publish.invalid' && str_contains((string)($cBad['message'] ?? ''), $cCase[1]),
            't487 publish invalid ' . $cCase[1],
            json_encode($cBad, JSON_UNESCAPED_UNICODE)
        );
    }
    // 保存 defaultPath=/live → 生成 /live/<id> 映射并应用；幂等重复保存 affected 为空。
    $cSaved = $cReq('publish.settings.save', ['defaultPath' => '/live', 'root' => 'auto', 'aliases' => [], 'if_digest' => $cDigest]);
    $cDigest2 = (string)($cSaved['data']['digest'] ?? '');
    $cPaths = [];
    foreach ($cCaptured as $cEntry) {
        if (is_array($cEntry) && !empty($cEntry['mapping'])) {
            $cPaths[] = (string)($cEntry['path'] ?? '');
        }
    }
    check(
        ($cSaved['ok'] ?? false) === true && $cDigest2 !== '' && $cDigest2 !== $cDigest
            && in_array('/live/' . $cDiskId, $cPaths, true)
            && (!$cLinux || in_array('/live/' . $cMemId, $cPaths, true)),
        't487 publish settings save applies multi-prefix mapping entries',
        json_encode(['paths' => $cPaths, 'saved' => $cSaved['data']['apply'] ?? null, 'resp' => array_intersect_key($cSaved, array_flip(['ok', 'code', 'message', 'status'])), 'digest2' => $cDigest2, 'digest1' => $cDigest], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $cIdem = $cReq('publish.settings.save', ['defaultPath' => '/live', 'root' => 'auto', 'aliases' => [], 'if_digest' => $cDigest2]);
    check(
        ($cIdem['ok'] ?? false) === true && (array)($cIdem['data']['affected'] ?? null) === [],
        't487 publish settings repeated save idempotent (no affected)',
        json_encode($cIdem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 额外前缀 /live 与 default '/' 同时生效；删除前缀后对应映射消失。
    $cDigest3 = (string)($cIdem['data']['digest'] ?? '');
    $cWithAlias = $cReq('publish.settings.save', ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [['prefix' => '/live', 'root' => 'auto']], 'if_digest' => $cDigest3]);
    $cDigest4 = (string)($cWithAlias['data']['digest'] ?? '');
    $cAliasPaths = [];
    foreach ($cCaptured as $cEntry) {
        if (is_array($cEntry) && !empty($cEntry['mapping']) && ($cEntry['channel_id'] ?? '') === $cDiskId) {
            $cAliasPaths[] = (string)($cEntry['path'] ?? '');
        }
    }
    check(
        ($cWithAlias['ok'] ?? false) === true
            && in_array('/' . $cDiskId, $cAliasPaths, true) && in_array('/live/' . $cDiskId, $cAliasPaths, true),
        't487 alias prefix yields both URLs',
        json_encode($cAliasPaths)
    );
    $cRemoved = $cReq('publish.settings.save', ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'if_digest' => $cDigest4]);
    $cRemainPaths = [];
    foreach ($cCaptured as $cEntry) {
        if (is_array($cEntry) && !empty($cEntry['mapping']) && ($cEntry['channel_id'] ?? '') === $cDiskId) {
            $cRemainPaths[] = (string)($cEntry['path'] ?? '');
        }
    }
    check(
        ($cRemoved['ok'] ?? false) === true && in_array('/' . $cDiskId, $cRemainPaths, true) && !in_array('/live/' . $cDiskId, $cRemainPaths, true),
        't487 removed alias no longer mapped'
    );
    // 显式存储根（磁盘目录）：pubd 按显式根暴露；内存输出 pubm 不在该根下 → 未暴露（自定义）。
    $cRootDir = $cTmp . '/media/hls';
    $cDigest5 = (string)($cRemoved['data']['digest'] ?? '');
    $cExplicit = $cReq('publish.settings.save', ['defaultPath' => '/live', 'root' => $cRootDir, 'aliases' => [], 'if_digest' => $cDigest5]);
    $cExpGet = $cReq('publish.settings', []);
    $cPubdUrls = (array)($cExpGet['data']['channels']['pubd']['outputs'][0]['urls'] ?? []);
    $cPubmUrls = (array)($cExpGet['data']['channels']['pubm']['outputs'][0]['urls'] ?? []);
    check(
        ($cExplicit['ok'] ?? false) === true
            && in_array('/live/' . $cDiskId . '/playlist.m3u8', $cPubdUrls, true)
            && ($cLinux
                ? ($cPubmUrls === [] && ($cExpGet['data']['channels']['pubm']['outputs'][0]['custom'] ?? false) === true)
                : (in_array('/live/' . $cMemId . '/playlist.m3u8', $cPubmUrls, true) || $cExpGet['data']['channels']['pubm']['outputs'][0]['custom'] === true)),
        't487 explicit publish root exposes only outputs under root and marks others custom',
        json_encode(['pubd' => $cPubdUrls, 'pubm' => $cPubmUrls], JSON_UNESCAPED_UNICODE)
    );
    // 合成映射片段（多前缀 handle_path）与旧条目并存。
    $cDigest6 = (string)($cExplicit['data']['digest'] ?? '');
    // P1-4a/R1 准备：新增一个 follow 输出频道（pathMode=follow，无显式 path）。
    $cPubfName = 'pubflw47';
    $cPubfId = \Streaming\Kernel\ChannelId::derive($cPubfName, static fn (string $c): bool => false);
    $store->upsertChannel($cPubfName, 'transcode', 'pubflw47-digest', false, $cPubfId);
    file_put_contents($cTmp . '/tvlist/' . $cPubfName . '.tvlist', $cBase . "#outputs.0.pathMode follow\n#outputs.0.storage.mode disk\n");
    $cPubfExpected = \Streaming\Kernel\PublishSettings::followTarget(
        ['paths' => ['media' => $cTmp . '/media'], 'storage' => $cCfg['storage']],
        ['defaultPath' => '/live', 'root' => $cRootDir, 'aliases' => [], 'port' => 0],
        $cPubfId
    )['root'];
    $cEntrySaved = $cReq('publish.save', ['channel' => 'pubd', 'output' => '', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'access' => 'public']);
    $cLegacyPaths = [];
    $cMapPubfAfterSave = false;
    foreach ($cCaptured as $cEntry) {
        if (is_array($cEntry)) {
            $cLegacyPaths[] = (string)($cEntry['path'] ?? '');
            if (!empty($cEntry['mapping']) && ($cEntry['channel'] ?? '') === $cPubfName) {
                $cMapPubfAfterSave = true;
            }
        }
    }
    check(
        ($cEntrySaved['ok'] ?? false) === true && in_array('/live/' . $cDiskId, $cLegacyPaths, true)
            && !in_array('/live/' . $cDiskId . '/extra', $cLegacyPaths, true),
        't488 legacy publish entry still saves /live/<id> path',
        json_encode($cLegacyPaths)
    );
    check($cMapPubfAfterSave, 'r1 publish.save keeps settings mapping entries', json_encode($cLegacyPaths, JSON_UNESCAPED_UNICODE));
    // R1：删除单个入口也不得移除 settings 映射入口。
    $cCaptured = [];
    $cDelEntry = $cReq('publish.delete', ['id' => (string)($cEntrySaved['data']['entry']['id'] ?? '')]);
    $cMapPubfAfterDelete = false;
    foreach ($cCaptured as $cEntry) {
        if (is_array($cEntry) && !empty($cEntry['mapping']) && ($cEntry['channel'] ?? '') === $cPubfName) {
            $cMapPubfAfterDelete = true;
        }
    }
    check(
        ($cDelEntry['ok'] ?? false) === true && $cMapPubfAfterDelete,
        'r1 publish.delete keeps settings mapping entries'
    );
    // P1-4a：follow 输出 walk 单入口发布时必须用 settings 推导的 follow 目录，而不是空 target 422。
    $cCaptured = [];
    $cPubfSave = $cReq('publish.save', ['channel' => $cPubfName, 'output' => '', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'access' => 'intranet']);
    check(
        ($cPubfSave['ok'] ?? false) === true
            && ($cPubfSave['data']['entry']['target'] ?? '') === $cPubfExpected
            && $cPubfExpected !== '',
        'p1-4a control publish.save resolves follow output target',
        json_encode(['target' => $cPubfSave['data']['entry']['target'] ?? null, 'expected' => $cPubfExpected, 'message' => $cPubfSave['message'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // P1-4a：HttpKernel 的 publishTargetInfo / derivedServiceEntries 同样解析 follow 目录。
    $cKernel = new \Streaming\Http\HttpKernel(
        $cCfg, $store, $engine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19999'), $context, null, null
    );
    $cHttpTarget = (new ReflectionMethod($cKernel, 'publishTargetInfo'))->invoke($cKernel, $cPubfName, '');
    $cDerived = (new ReflectionMethod($cKernel, 'derivedServiceEntries'))->invoke($cKernel);
    $cDerivedPubf = null;
    foreach ((array)$cDerived as $cDerivedEntry) {
        if (is_array($cDerivedEntry) && ($cDerivedEntry['channel'] ?? '') === $cPubfName) {
            $cDerivedPubf = $cDerivedEntry;
            break;
        }
    }
    check(
        ($cHttpTarget['target'] ?? '') === $cPubfExpected
            && is_array($cDerivedPubf) && ($cDerivedPubf['target'] ?? '') === $cPubfExpected,
        'p1-4a http publishTargetInfo and derived entries resolve follow target',
        json_encode(['http' => $cHttpTarget['target'] ?? null, 'derived' => $cDerivedPubf['target'] ?? null, 'expected' => $cPubfExpected], JSON_UNESCAPED_SLASHES)
    );
    // R2/P2-6：defer→finalize 传给 finalize 的 entries 必须与 defer 同步一致（含 mappingEntries）。
    if (DIRECTORY_SEPARATOR === '/') {
        $r2Root = $tmp . '/r2-finalizer';
        @mkdir($r2Root . '/bin', 0700, true);
        @mkdir($r2Root . '/config', 0700, true);
        $r2PayloadFile = $r2Root . '/payload.json';
        $r2Franken = $r2Root . '/bin/frankenphp';
        file_put_contents($r2Franken, "#!/bin/sh\nprintf '%s' \"\$3\" > " . escapeshellarg($r2PayloadFile) . "\n");
        @chmod($r2Franken, 0755);
        file_put_contents($r2Root . '/bin/tva-publish-finalize', "<?php\n");
        $r2Captured = [];
        $r2Sync = static function (array $entries, bool $selfTest) use (&$r2Captured, $r2Root): array {
            $r2Captured = $entries;
            return [
                'applied' => false, 'pending' => true, 'mode' => 'access_filter',
                'groups' => count($entries), 'site' => $r2Root . '/site.caddy', 'rules' => [],
                'backup' => $r2Root . '/backup', 'groups_detail' => [],
                'stream_port' => 0, 'stream_site' => '',
            ];
        };
        $r2Cfg = $cCfg;
        $r2Cfg['paths']['root'] = $r2Root;
        $r2Cfg['paths']['config'] = $r2Root . '/config';
        $r2Cfg['publish'] = array_merge(
            is_array($r2Cfg['publish'] ?? null) ? $r2Cfg['publish'] : [],
            ['caddy_bin' => $r2Franken]
        );
        $r2Server = new \Streaming\Control\ControlServer('tcp://127.0.0.1:19992', $store, $engine, $supervisor, $context, $r2Cfg, $r2Sync, null);
        $r2Req = static fn (string $action, array $payload = []): array => $r2Server->handle([
            'request_id' => 'r2-' . bin2hex(random_bytes(4)), 'actor' => 'test', 'action' => $action, 'payload' => $payload,
        ]);
        $r2Digest = (string)($r2Req('publish.settings')['data']['digest'] ?? '');
        $r2Saved = $r2Req('publish.settings.save', ['defaultPath' => '/', 'root' => $cRootDir, 'aliases' => [], 'if_digest' => $r2Digest]);
        $r2Payload = null;
        for ($r2Try = 0; $r2Try < 60; $r2Try++) {
            if (is_file($r2PayloadFile) && filesize($r2PayloadFile) > 0) {
                $r2Payload = json_decode((string)@file_get_contents($r2PayloadFile), true);
                break;
            }
            usleep(50000);
        }
        $r2IdsCaptured = [];
        $r2MapCaptured = 0;
        foreach ($r2Captured as $r2Entry) {
            if (is_array($r2Entry)) {
                $r2IdsCaptured[] = (string)($r2Entry['id'] ?? '');
                if (!empty($r2Entry['mapping'])) {
                    $r2MapCaptured++;
                }
            }
        }
        $r2IdsPayload = [];
        $r2MapPayload = 0;
        $r2PayloadEntries = is_array($r2Payload['entries'] ?? null) ? $r2Payload['entries'] : [];
        foreach ($r2PayloadEntries as $r2Entry) {
            if (is_array($r2Entry)) {
                $r2IdsPayload[] = (string)($r2Entry['id'] ?? '');
                if (!empty($r2Entry['mapping'])) {
                    $r2MapPayload++;
                }
            }
        }
        sort($r2IdsCaptured);
        sort($r2IdsPayload);
        check(
            ($r2Saved['ok'] ?? false) === true && is_array($r2Payload)
                && $r2MapCaptured > 0 && $r2MapPayload === $r2MapCaptured
                && $r2IdsPayload === $r2IdsCaptured
                && ($r2Payload['publish_settings']['defaultPath'] ?? '') === '/',
            'r2 finalizer receives same entries and mappingEntries as defer sync',
            json_encode(['saved' => $r2Saved['message'] ?? null, 'captured' => $r2IdsCaptured, 'payload' => $r2IdsPayload, 'maps' => [$r2MapCaptured, $r2MapPayload]], JSON_UNESCAPED_UNICODE)
        );
    } else {
        check(true, 'r2 finalizer receives same entries and mappingEntries as defer sync (linux only)');
    }
    file_put_contents($cTmp . '/site.caddy', ":19999 {\n\troute {\n\t}\n}\n");
    $cFragment = new \Streaming\Kernel\PublishFragment($cTmp . '/site.caddy', $cTmp . '/rules');
    $cRender = $cFragment->render([
        ['id' => 'map-1', 'channel' => 'pubd', 'channel_id' => $cDiskId, 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/' . $cDiskId, 'target' => $cRootDir . '/' . $cDiskId, 'access' => 'intranet', 'mapping' => true],
        ['id' => 'map-2', 'channel' => 'pubd', 'channel_id' => $cDiskId, 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/' . $cDiskId, 'target' => $cRootDir . '/' . $cDiskId, 'access' => 'intranet', 'mapping' => true],
    ], \Streaming\Kernel\PublishFragment::MODE_REMOTE_IP);
    check(
        str_contains($cRender['content'], 'handle_path /live/' . $cDiskId . '/*')
            && str_contains($cRender['content'], 'handle_path /' . $cDiskId . '/*')
            && str_contains($cRender['content'], 'root * ' . $cRootDir . '/' . $cDiskId),
        't487 publish fragment renders multi-prefix handle_path mappings'
    );
    $cMapping = $cFragment->mapping(['mode' => 'frampp-subpath', 'channel_id' => $cDiskId, 'target' => $cRootDir . '/' . $cDiskId, 'path' => '/live/' . $cDiskId, 'kind' => 'HLS']);
    check(
        is_array($cMapping) && $cMapping['paths'] === ['/live/' . $cDiskId, '/live/' . $cDiskId . '/*']
            && $cMapping['url'] === '/live/' . $cDiskId . '/playlist.m3u8',
        't487 publish fragment mapping uses configured prefix'
    );
    // 服务访问页形态与页面脚本接线。
    $cPage = \Streaming\Http\View::services([
        'services' => [], 'channels' => [], 'source' => 'derived',
        'publishSettings' => [
            'settings' => ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [['prefix' => '/live', 'root' => 'auto']], 'port' => 0],
            'digest' => 'd1', 'hasSettings' => false,
            'exposure' => ['pubc' => ['outputs' => [['name' => 'hls', 'kind' => 'HLS', 'target' => '/x/pubc', 'urls' => []]], 'urls' => [], 'custom' => true, 'note' => '自定义输出目录，未通过服务访问提供']],
            'tmpfs' => ['default' => '/dev/shm', 'serviceRoot' => 'streaming2026/live-transcoder'],
        ],
    ], ['caps' => []]);
    check(
        str_contains($cPage, '缺省路径与存储根映射') && str_contains($cPage, 'id="publish-settings-init"')
            && str_contains($cPage, 'data-action="publish-settings-save"') && str_contains($cPage, 'data-action="publish-settings-apply"')
            && str_contains($cPage, 'data-action="pub-alias-add"') && str_contains($cPage, '自定义输出目录，未通过服务访问提供')
            && str_contains($cPage, 'value="/live"'),
        't487 services page renders mapping settings card and custom output notice'
    );
    $cAppJs = (string)file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($cAppJs, 'publish-settings-save') && str_contains($cAppJs, 'pub-alias-add')
            && str_contains($cAppJs, '/api/v1/publish/settings') && str_contains($cAppJs, 'preview: true')
            && str_contains($cAppJs, '/api/v1/publish/apply'),
        't487 app.js wires publish settings save/preview/apply'
    );
    $cViewSrc = (string)file_get_contents($root . '/src/Http/View.php');
    check(
        str_contains($cViewSrc, "publishExposure") && str_contains($cViewSrc, "publish_custom"),
        't487 channel list/detail render custom output notice'
    );
    $cHttpSrc = (string)file_get_contents($root . '/src/Http/HttpKernel.php');
    check(
        str_contains($cHttpSrc, '/api/v1/publish/settings') && str_contains($cHttpSrc, 'publish.settings.save')
            && str_contains($cHttpSrc, '/api/v1/publish/apply'),
        't487 http routes for publish settings/apply'
    );

    // ===== W88/T4-98：默认输出跟随服务访问、目录归属/类型与受影响分类 =====
    $fApp = ['paths' => ['media' => $cTmp . '/media', 'config' => $cTmp . '/config'], 'storage' => $cCfg['storage']];
    $fId = \Streaming\Kernel\ChannelId::derive('follow1', static fn (string $c): bool => false);
    $fData = ['storage' => ['maxBytes' => 1048576], 'outputs' => [['name' => 'hls', 'type' => 'hls', 'pathMode' => 'follow', 'storage' => ['mode' => 'memory']]]];
    $fAuto = \Streaming\Kernel\PublishMapping::exposureForChannel($fApp, ['defaultPath' => '/'], $fId, $fData)['outputs'][0] ?? [];
    check(
        ($fAuto['service_access']['followsDefault'] ?? false) === true
            && ($fAuto['service_access']['exposed'] ?? false) === true
            && ($fAuto['service_access']['prefix'] ?? '') === '/'
            && ($fAuto['service_access']['url'] ?? '') === '/' . $fId . '/playlist.m3u8'
            && ($fAuto['service_access']['rootType'] ?? '') === ($cLinux ? 'memory' : 'disk'),
        't498 follow output auto root metadata',
        json_encode($fAuto, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $fLive = \Streaming\Kernel\PublishMapping::exposureForChannel($fApp, ['defaultPath' => '/live'], $fId, $fData)['outputs'][0] ?? [];
    check(
        ($fLive['service_access']['url'] ?? '') === '/live/' . $fId . '/playlist.m3u8'
            && ($fLive['service_access']['prefix'] ?? '') === '/live',
        't498 follow output moves with defaultPath'
    );
    $fExplicit = \Streaming\Kernel\PublishMapping::exposureForChannel($fApp, ['defaultPath' => '/live', 'root' => $cTmp . '/media/hls'], $fId, $fData)['outputs'][0] ?? [];
    check(
        ($fExplicit['service_access']['url'] ?? '') === '/live/' . $fId . '/playlist.m3u8'
            && ($fExplicit['service_access']['rootType'] ?? '') === 'disk'
            && ($fExplicit['service_access']['root'] ?? '') === $cTmp . '/media/hls',
        't498 follow output under explicit publish root',
        json_encode($fExplicit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $fCustData = ['outputs' => [['name' => 'hls', 'type' => 'hls', 'pathMode' => 'custom', 'path' => $cTmp . '/custom/' . $fId]]];
    $fCust = \Streaming\Kernel\PublishMapping::exposureForChannel($fApp, ['defaultPath' => '/'], $fId, $fCustData)['outputs'][0] ?? [];
    check(
        ($fCust['service_access']['followsDefault'] ?? true) === false
            && ($fCust['service_access']['exposed'] ?? true) === false
            && ($fCust['service_access']['rootType'] ?? '') === 'custom'
            && array_key_exists('url', $fCust['service_access']) && $fCust['service_access']['url'] === null
            && ($fCust['custom'] ?? false) === true,
        't498 custom output outside roots not exposed'
    );
    $fCustUnderData = ['outputs' => [['name' => 'hls', 'type' => 'hls', 'pathMode' => 'custom', 'path' => $cTmp . '/media/hls/' . $fId]]];
    $fCustUnder = \Streaming\Kernel\PublishMapping::exposureForChannel($fApp, ['defaultPath' => '/'], $fId, $fCustUnderData)['outputs'][0] ?? [];
    check(
        ($fCustUnder['service_access']['followsDefault'] ?? true) === false
            && ($fCustUnder['service_access']['exposed'] ?? false) === true
            && ($fCustUnder['service_access']['url'] ?? '') === '/' . $fId . '/playlist.m3u8'
            && ($fCustUnder['service_access']['rootType'] ?? '') === 'disk',
        't498 custom output under root exposed with custom flag false'
    );
    $fAffFollow = \Streaming\Kernel\PublishMapping::affected($fApp, ['defaultPath' => '/'], ['defaultPath' => '/live'], [['channel' => 'follow1', 'channel_id' => $fId, 'data' => $fData]]);
    $fAffCustom = \Streaming\Kernel\PublishMapping::affected($fApp, ['defaultPath' => '/'], ['defaultPath' => '/live'], [['channel' => 'follow1', 'channel_id' => $fId, 'data' => $fCustUnderData]]);
    check(
        ($fAffFollow[0]['changeKind'] ?? '') === 'follow' && ($fAffFollow[0]['followsDefault'] ?? false) === true
            && in_array('/' . $fId . '/playlist.m3u8', (array)$fAffFollow[0]['old_urls'], true)
            && in_array('/live/' . $fId . '/playlist.m3u8', (array)$fAffFollow[0]['new_urls'], true)
            && ($fAffCustom[0]['changeKind'] ?? '') === 'custom' && ($fAffCustom[0]['followsDefault'] ?? true) === false,
        't498 affected list distinguishes follow vs custom',
        json_encode(['follow' => $fAffFollow, 'custom' => $fAffCustom], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $fFtDisk = \Streaming\Kernel\PublishSettings::followTarget($fApp, ['root' => $cTmp . '/media/hls'], $fId);
    $fFtCustom = \Streaming\Kernel\PublishSettings::followTarget($fApp, ['root' => $cTmp . '/custom'], $fId);
    check(
        ($fFtDisk['mode'] ?? '') === 'disk' && ($fFtDisk['root'] ?? '') === $cTmp . '/media/hls/' . $fId && ($fFtDisk['type'] ?? '') === 'disk'
            && ($fFtCustom['root'] ?? '') === $cTmp . '/custom/' . $fId
            && ($fFtCustom['type'] ?? '') === (\Streaming\Infrastructure\StorageGuard::isTmpfs($cTmp . '/custom') === true ? 'memory' : 'custom'),
        't498 followTarget explicit disk/custom roots'
    );
    if ($cLinux) {
        $fFtTmp = \Streaming\Kernel\PublishSettings::followTarget($fApp, ['root' => '/dev/shm'], $fId);
        check(
            ($fFtTmp['mode'] ?? '') === 'memory' && ($fFtTmp['root'] ?? '') === '/dev/shm/' . $fId
                && ($fFtTmp['type'] ?? '') === 'memory' && ($fFtTmp['mount'] ?? '') === '/dev/shm',
            't498 followTarget explicit tmpfs root'
        );
    } else {
        check(true, 't498 followTarget explicit tmpfs root skipped on non-tmpfs platform');
    }
    $fChk = $cReq('publish.path_check', ['channel' => 'pubd', 'mode' => 'custom', 'path' => $cTmp . '/custom/' . $cDiskId]);
    $fChkBad = $cReq('publish.path_check', ['channel' => 'pubd', 'mode' => 'custom', 'path' => 'relative/path']);
    $fChkFollow = $cReq('publish.path_check', ['channel' => 'pubd', 'mode' => 'follow']);
    check(
        ($fChk['ok'] ?? false) === true && ($fChk['data']['rootType'] ?? '') === 'custom' && ($fChk['data']['exposed'] ?? true) === false
            && ($fChkBad['status'] ?? 0) === 422 && ($fChkBad['code'] ?? '') === 'publish.invalid'
            && ($fChkFollow['ok'] ?? false) === true && ($fChkFollow['data']['followsDefault'] ?? false) === true,
        't498 publish path-check validates paths and follow mode',
        json_encode(['chk' => $fChk['data'] ?? null, 'bad' => $fChkBad['message'] ?? null], JSON_UNESCAPED_UNICODE)
    );
    @mkdir($cTmp . '/config', 0700, true);
    $fRegistry = new \Streaming\Kernel\PublishRegistry($cTmp . '/config/publish.json');
    $fRegistry->saveSettings(['defaultPath' => '/', 'root' => $cTmp . '/media/hls', 'aliases' => [], 'port' => 0]);
    // 保存/删除入口必须保留 settings 与 mapping_state（真实站点验收 P0）。
    $fRegistry->saveMappingState(['published' => true, 'pending' => false]);
    $fRegistry->save([['id' => 'e1', 'channel' => 'c', 'mode' => 'frampp-subpath', 'path' => '/live/c']]);
    check(
        ($fRegistry->settings()['root'] ?? '') === $cTmp . '/media/hls'
            && ($fRegistry->mappingState()['published'] ?? false) === true
            && count($fRegistry->all()) === 1,
        'w94 save entries keeps settings and mapping_state'
    );
    // 上面的最小入口夹具只用于验证 save() 保留 settings/mapping_state；清掉以免污染后续 publish.save 的入口校验。
    $fRegistry->save([]);
    $fCtx = new RuntimeContext(
        root: $root,
        paths: ['config' => $cTmp . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $cTmp . '/tvlist', 'media' => $cTmp . '/media'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        storage: $cCfg['storage'],
    );
    $fPlanBase = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n";
    $fPlan = $planner->plan($loader->loadString($fPlanBase . "#outputs.0.pathMode follow\n#outputs.0.storage.mode disk\n#storage.maxBytes 1048576\n", 't498fl'), $fCtx);
    $fPlanId = \Streaming\Kernel\ChannelId::derive('t498fl', static fn (string $c): bool => false);
    $fRegistry->saveSettings(['defaultPath' => '/', 'root' => $cTmp . '/custom', 'aliases' => [], 'port' => 0]);
    $fPlan2 = $planner->plan($loader->loadString($fPlanBase . "#outputs.0.pathMode follow\n#outputs.0.storage.mode disk\n#storage.maxBytes 1048576\n", 't498fl'), $fCtx);
    check(
        $fPlan->processes[0]->labels['outputTarget'] === $cTmp . '/media/hls/' . $fPlanId
            && $fPlan2->processes[0]->labels['outputTarget'] === $cTmp . '/custom/' . $fPlanId
            && $fPlan->processes[0]->labels['storageMode'] === 'disk',
        't498 follow output target follows publish root without tvlist rewrite',
        $fPlan->processes[0]->labels['outputTarget'] . ' / ' . $fPlan2->processes[0]->labels['outputTarget']
    );
    $fWizardCtx = ['profiles' => [], 'media' => $cTmp . '/media', 'tmpfs' => ['mounts' => [], 'default' => null, 'serviceRoot' => $cServiceRoot, 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1], 'publishSettings' => ['settings' => ['defaultPath' => '/live', 'root' => 'auto', 'aliases' => [], 'port' => 0]]];
    $fWizardHtml = \Streaming\Http\View::newChannel($fWizardCtx + ['advanced' => true]);
    check(
        str_contains($fWizardHtml, '#outputs.0.pathMode follow') && str_contains($fWizardHtml, 'id="wiz-init"')
            && str_contains($fWizardHtml, '"followRootType"') && str_contains($fWizardHtml, 'id="quick-storage-hint"') === false,
        't498 advanced wizard defaults to follow service access'
    );
    $fAppJs = (string)file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($fAppJs, 'pathMode') && str_contains($fAppJs, '/api/v1/publish/path-check') && str_contains($fAppJs, 'data-path-hint')
            && str_contains($fAppJs, '跟随服务访问') && str_contains($fAppJs, '自定义目录（用户管理）') && str_contains($fAppJs, '服务访问子目录'),
        't498 app.js renders follow/custom path mode, hints and live validation'
    );
    $fViewSrc = (string)file_get_contents($root . '/src/Http/View.php');
    $fKernelSrc = (string)file_get_contents($root . '/src/Http/HttpKernel.php');
    check(
        str_contains($fViewSrc, '跟随服务访问') && str_contains($fKernelSrc, 'publishExposure')
            && str_contains($fKernelSrc, '/api/v1/publish/path-check'),
        't498 view/kernel wire follow hints and service_access metadata'
    );

    // ===== W90/T4-98：derived 配额、专用流端口片段、发布状态提示 =====
    $fRegistry->saveSettings(['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 0]);
    $fFollowNoQuota = $fPlanBase . "#outputs.0.pathMode follow\n#outputs.0.storage.mode memory\n";
    $fFollowExplicit = $fPlanBase . "#outputs.0.pathMode follow\n#outputs.0.storage.mode memory\n#storage.maxBytes 1048576\n";
    $fFollowZero = $fPlanBase . "#outputs.0.pathMode follow\n#outputs.0.storage.mode memory\n#storage.maxBytes 0\n";
    $fCustomNoQuota = $fPlanBase . "#outputs.0.pathMode custom\n#outputs.0.storage.mode memory\n#outputs.0.storage.mount /dev/shm\n#outputs.0.storage.root /dev/shm/{$cServiceRoot}/x\n";
    if ($cLinux) {
        $fDerivedPlan = $planner->plan($loader->loadString($fFollowNoQuota, 't498der'), $fCtx);
        $fDerivedLabels = $fDerivedPlan->processes[0]->labels;
        $fFree = (int)\Streaming\Infrastructure\TmpfsManager::detect(['storage' => $cCfg['storage']])['mounts'][0]['free'];
        $fExpectQuota = (int)min(1073741824, floor($fFree * 0.5));
        $fExpectQuota = max(min($fExpectQuota, (int)floor($fFree * 0.8)), min(16777216, (int)floor($fFree * 0.8)));
        check(
            ($fDerivedLabels['storageMaxBytesDerived'] ?? '') === '1'
                && (string)($fDerivedLabels['storageMaxBytes'] ?? '') === (string)$fExpectQuota
                && $fExpectQuota > 0 && $fExpectQuota <= (int)floor($fFree * 0.8),
            't498 follow memory output derives default quota from mount free',
            json_encode(['quota' => $fExpectQuota, 'labels' => $fDerivedLabels['storageMaxBytes'] ?? null, 'free' => $fFree])
        );
        $fExplicitPlan = $planner->plan($loader->loadString($fFollowExplicit, 't498exp'), $fCtx);
        check(
            ($fExplicitPlan->processes[0]->labels['storageMaxBytesDerived'] ?? 'x') === ''
                && ($fExplicitPlan->processes[0]->labels['storageMaxBytes'] ?? '') === '1048576',
            't498 explicit storage.maxBytes wins over derived quota'
        );
        $fZeroErr = '';
        try {
            $planner->plan($loader->loadString($fFollowZero, 't498zero'), $fCtx);
        } catch (\Throwable $e) {
            $fZeroErr = $e->getMessage();
        }
        check(str_contains($fZeroErr, 'storage.maxBytes'), 't498 explicit storage.maxBytes 0 rejected', $fZeroErr);
    } else {
        check(true, 't498 derived quota tests skipped (no tmpfs)');
        check(true, 't498 explicit quota test skipped on non-tmpfs platform');
        check(true, 't498 explicit zero quota test skipped on non-tmpfs platform');
    }
    $fCustomErr = '';
    try {
        $planner->plan($loader->loadString($fCustomNoQuota, 't498cust'), $fCtx);
    } catch (\Throwable $e) {
        $fCustomErr = $e->getMessage();
    }
    check(
        str_contains($fCustomErr, 'storage.maxBytes') || (!$cLinux && str_contains($fCustomErr, 'storage.tmpfs.invalid')),
        't498 custom memory output still requires explicit quota',
        $fCustomErr
    );
    $fDataNoQuota = ['storage' => [], 'outputs' => [['name' => 'hls', 'type' => 'hls', 'pathMode' => 'follow', 'storage' => ['mode' => 'memory']]]];
    $fDerivedExposure = \Streaming\Kernel\PublishMapping::exposureForChannel($fApp, ['defaultPath' => '/', 'root' => 'auto'], $fId, $fDataNoQuota)['outputs'][0]['service_access'] ?? [];
    check(
        array_key_exists('effectiveMaxBytes', $fDerivedExposure) && array_key_exists('derivedMaxBytes', $fDerivedExposure)
            && ($cLinux
                ? (($fDerivedExposure['derivedMaxBytes'] ?? false) === true && (int)($fDerivedExposure['effectiveMaxBytes'] ?? 0) > 0)
                : (($fDerivedExposure['derivedMaxBytes'] ?? true) === false)),
        't498 service_access exposes effectiveMaxBytes/derivedMaxBytes',
        json_encode($fDerivedExposure, JSON_UNESCAPED_UNICODE)
    );
    // 专用流端口片段：只含流映射 + /admin* 404，无管理入口。
    $fEntriesForPort = [
        ['id' => 'm1', 'channel' => 'pubd', 'channel_id' => $cDiskId, 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/' . $cDiskId, 'target' => $cTmp . '/media/hls/' . $cDiskId, 'access' => 'intranet', 'mapping' => true],
        ['id' => 'm2', 'channel' => 'pubd', 'channel_id' => $cDiskId, 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/' . $cDiskId, 'target' => $cTmp . '/media/hls/' . $cDiskId, 'access' => 'public', 'mapping' => true],
    ];
    $fDedicated = (new \Streaming\Kernel\PublishFragment($cTmp . '/site.caddy', $cTmp . '/rules'))->renderDedicated($fEntriesForPort, 18111, \Streaming\Kernel\PublishFragment::MODE_REMOTE_IP);
    check(
        str_starts_with($fDedicated['content'], ':18111 {')
            && str_contains($fDedicated['content'], 'path /admin /admin/*')
            && str_contains($fDedicated['content'], 'respond @tva_stream_admin 404')
            && str_contains($fDedicated['content'], 'handle_path /' . $cDiskId . '/*')
            && str_contains($fDedicated['content'], 'handle_path /live/' . $cDiskId . '/*')
            && !str_contains($fDedicated['content'], 'admin/signin') && count($fDedicated['groups']) === 2,
        'w90 dedicated stream port fragment has multi-prefix mappings and admin rejection'
    );
    $fPortBad = '';
    try {
        (new \Streaming\Kernel\PublishFragment($cTmp . '/site.caddy', $cTmp . '/rules'))->renderDedicated($fEntriesForPort, 80);
    } catch (\Throwable $e) {
        $fPortBad = $e->getMessage();
    }
    check(str_contains($fPortBad, '1024-65535'), 'w90 dedicated port outside 1024-65535 rejected');
    // 独立端口发布已取消：手动创建/保存 dedicated-port 明确拒绝（422 publish.deprecated）。
    $fOldDed = $cReq('publish.save', ['channel' => 'pubd', 'output' => '', 'kind' => 'HLS', 'mode' => 'dedicated-port', 'port' => 18105, 'access' => 'public']);
    $fOldDedEntry = $cReq('publish.settings', []);
    $fDigestNow = (string)($fOldDedEntry['data']['digest'] ?? '');
    $fLegendState = (new \Streaming\Kernel\PublishRegistry($cTmp . '/config/publish.json'))->find((string)($fOldDed['data']['entry']['id'] ?? ''));
    $fPortConflict = $cReq('publish.settings.save', ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 18105, 'if_digest' => $fDigestNow]);
    $fPortMgmt = $cReq('publish.settings.save', ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 18100, 'if_digest' => $fDigestNow]);
    $fPortLow = $cReq('publish.settings.save', ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 80, 'if_digest' => $fDigestNow]);
    check(
        ($fOldDed['ok'] ?? true) === false && ($fOldDed['code'] ?? '') === 'publish.deprecated' && ($fOldDed['status'] ?? 0) === 422
            && ($fPortConflict['ok'] ?? false) === true && !array_key_exists('port', (array)($fPortConflict['data']['settings'] ?? []))
            && ($fPortMgmt['ok'] ?? false) === true && ($fPortLow['ok'] ?? false) === true,
        'w90 dedicated-port save rejected and publish.port removed/ignored',
        json_encode([
            'oldDed' => ['ok' => $fOldDed['ok'] ?? null, 'code' => $fOldDed['code'] ?? null, 'message' => $fOldDed['message'] ?? null, 'id' => $fOldDed['data']['entry']['id'] ?? null],
            'legend' => array_intersect_key((array)($fLegendState ?? []), ['id' => 1, 'mode' => 1, 'port' => 1]),
            'conflict' => ['status' => $fPortConflict['status'] ?? null, 'code' => $fPortConflict['code'] ?? null, 'message' => $fPortConflict['message'] ?? null],
            'mgmt' => ['status' => $fPortMgmt['status'] ?? null, 'code' => $fPortMgmt['code'] ?? null],
            'low' => ['status' => $fPortLow['status'] ?? null, 'code' => $fPortLow['code'] ?? null],
        ], JSON_UNESCAPED_UNICODE)
    );
    $fPortSave = $cReq('publish.settings.save', ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 18101, 'if_digest' => $fDigestNow]);
    $fPortGet = $cReq('publish.settings', []);
    check(
        ($fPortSave['ok'] ?? false) === true && !array_key_exists('port', (array)($fPortSave['data']['settings'] ?? []))
            && ($fPortGet['data']['published'] ?? false) === true
            && (int)($fPortGet['data']['mappingState']['stream_port'] ?? -1) === 0,
        'w90 publish.port removed from settings and mapping state',
        json_encode(['save' => ['ok' => $fPortSave['ok'] ?? null, 'code' => $fPortSave['code'] ?? null, 'message' => $fPortSave['message'] ?? null], 'settings' => $fPortGet['data']['settings'] ?? null, 'mapping' => $fPortGet['data']['mappingState'] ?? [], 'published' => $fPortGet['data']['published'] ?? null], JSON_UNESCAPED_UNICODE)
    );
    $fReg = new \Streaming\Kernel\PublishRegistry($cTmp . '/config/publish.json');
    $fReg->saveMappingState(['applied' => false, 'pending' => true, 'at' => time(), 'stream_port' => 18101]);
    $fSavedNotApplied = $cReq('publish.settings', []);
    $fPageUnpublished = \Streaming\Http\View::services(['services' => [], 'channels' => [], 'publishSettings' => [
        'settings' => ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 18101], 'digest' => 'd', 'hasSettings' => true,
        'published' => false, 'exposure' => [], 'tmpfs' => [],
    ]], ['caps' => []]);
    $fPagePublished = \Streaming\Http\View::services(['services' => [], 'channels' => [], 'publishSettings' => [
        'settings' => ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 18101], 'digest' => 'd', 'hasSettings' => true,
        'published' => true, 'exposure' => [], 'tmpfs' => [],
    ]], ['caps' => []]);
    check(
        ($fSavedNotApplied['data']['published'] ?? true) === false
            && str_contains($fPageUnpublished, '已保存，应用并发布后生效')
            && str_contains($fPageUnpublished, '未发布 404 属预期')
            && str_contains($fPagePublished, '已应用并发布')
            && str_contains($fPagePublished, '管理端口：HTTP 18100 / HTTPS 18443')
            && !str_contains($fPagePublished, '专用流端口')
            && !str_contains($fPagePublished, 'id="pub-port"'),
        'w90 publish status hints unified across settings card/API'
    );
    $fAppJsW90 = (string)file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($fAppJsW90, '已保存，应用并发布后生效') && str_contains($fAppJsW90, '配额未填写时自动派生，可显式覆盖'),
        'w90 app.js hints unified for publish state and derived quota'
    );
    $fViewSrcW90 = (string)file_get_contents($root . '/src/Http/View.php');
    check(
        str_contains($fViewSrcW90, '跟随服务访问的内存输出留空时自动派生默认配额')
            && str_contains($fViewSrcW90, '重试发布') && str_contains($fViewSrcW90, 'wiz-publish-policy'),
        'w90 view hints derived quota and publish state'
    );
    // 访问策略沿用：新映射入口默认 intranet，同频道同目录旧 entry 沿用其 access/allow/deny。
    $fPolicyEntries = \Streaming\Kernel\PublishMapping::mappingEntries($fApp, ['defaultPath' => '/', 'root' => $cTmp . '/media/hls', 'aliases' => [], 'port' => 0], [
        ['channel' => 'pubd', 'channel_id' => $cDiskId, 'data' => ['outputs' => [['name' => 'hls', 'type' => 'hls', 'pathMode' => 'follow']]]],
    ], [
        ['id' => 'old', 'channel' => 'pubd', 'channel_id' => $cDiskId, 'target' => $cTmp . '/media/hls/' . $cDiskId, 'mode' => 'frampp-subpath', 'access' => 'custom', 'allow' => ['10.0.0.0/8'], 'deny' => ['10.9.9.9']],
    ]);
    check(
        ($fPolicyEntries[0]['access'] ?? '') === 'custom' && ($fPolicyEntries[0]['allow'][0] ?? '') === '10.0.0.0/8'
            && ($fPolicyEntries[0]['deny'][0] ?? '') === '10.9.9.9',
        'w90 mapping entry inherits legacy access policy for same channel/target'
    );

    $savedSettings = $setServer->handle([
        'request_id' => 'req-set-1', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['tick_ms' => 2000, 'log_keep_days' => 14]],
    ]);
    check(($savedSettings['ok'] ?? false) === true && ($savedSettings['data']['runtime']['tick_ms'] ?? 0) === 2000, 'stage7 settings saved');
    $settingsFile = $tmp . '/settings-config/runtime.json';
    check(is_file($settingsFile), 'stage7 settings file written');
    $savedJson = json_decode((string)file_get_contents($settingsFile), true);
    check(($savedJson['runtime']['log_keep_days'] ?? 0) === 14, 'stage7 settings merged');
    check(glob($tmp . '/settings-config/runtime.json.staging-*') === [], 'stage7 settings no staging residue');

    // T4-48：工具路径保存（config/tools.json）与白名单校验。
    $savedToolSettings = $setServer->handle([
        'request_id' => 'req-set-tools-1', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['tools' => ['ffmpeg' => '/opt/t/ffmpeg', 'tcpdump' => '/opt/t/tcpdump']],
    ]);
    $toolsFile = $tmp . '/settings-config/tools.json';
    check(($savedToolSettings['ok'] ?? false) === true && is_file($toolsFile), 't448 tools file written');
    $savedToolsJson = json_decode((string)file_get_contents($toolsFile), true);
    check(($savedToolsJson['tools']['ffmpeg'] ?? '') === '/opt/t/ffmpeg', 't448 tools saved');
    $badToolKey = $setServer->handle([
        'request_id' => 'req-set-tools-2', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['tools' => ['shell' => '/bin/sh']],
    ]);
    check(($badToolKey['code'] ?? '') === 'settings.invalid' && ($badToolKey['status'] ?? 0) === 422, 't448 tools whitelist');

    // T4-50b：控制面轮换令牌（写到测试根目录，环境变量来源时拒绝）。
    $tokenCtrlCfg = $setControlConfig;
    $tokenCtrlCfg['paths']['root'] = $tmp;
    $tokenCtrlServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19995', $store, $engine, $supervisor, $context, $tokenCtrlCfg, null, null
    );
    $tokenRotate = $tokenCtrlServer->handle([
        'request_id' => 'req-token-rotate', 'actor' => 'test', 'action' => 'token.rotate', 'payload' => [],
    ]);
    check(
        ($tokenRotate['ok'] ?? false) === true
            && preg_match('/^[0-9a-f]{48}$/', (string)($tokenRotate['data']['token'] ?? '')) === 1,
        't450b control token rotate'
    );
    check(is_file($tmp . '/var/state/api-token.txt'), 't450b control token file');
    $envTokenCfg = $tokenCtrlCfg;
    $envTokenCfg['api'] = ['token_source' => 'env'];
    $envTokenServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19994', $store, $engine, $supervisor, $context, $envTokenCfg, null, null
    );
    $envTokenRotate = $envTokenServer->handle([
        'request_id' => 'req-token-env', 'actor' => 'test', 'action' => 'token.rotate', 'payload' => [],
    ]);
    check(($envTokenRotate['code'] ?? '') === 'token.env', 't450b control token env refused');

    // BL-10（2026-12-30）：系统 API —— API Key 格式/哈希/状态、控制面动作与审计、管理页渲染。
    $bl10Issued = \Streaming\Kernel\ApiKey::issue();
    check(
        preg_match('/^tva_[a-f0-9]{8}_[a-f0-9]{64}$/', $bl10Issued['key']) === 1
            && \Streaming\Kernel\ApiKey::parseId($bl10Issued['key']) === $bl10Issued['id']
            && $bl10Issued['hash'] === hash('sha256', $bl10Issued['key'])
            && str_starts_with($bl10Issued['prefix'], 'tva_' . $bl10Issued['id'] . '_')
            && !str_contains($bl10Issued['prefix'], substr($bl10Issued['key'], -8)),
        'bl10 api key format/hash/prefix'
    );
    check(
        \Streaming\Kernel\ApiKey::parseId('tva_zzzz_not-a-key') === null
            && \Streaming\Kernel\ApiKey::parseId('TVA_01234567_' . str_repeat('a', 64)) === null
            && \Streaming\Kernel\ApiKey::normalizeScopes(['channels:read']) === ['channels:read']
            && \Streaming\Kernel\ApiKey::normalizeScopes('admin') === null
            && \Streaming\Kernel\ApiKey::normalizeScopes(null) === ['channels:read']
            && \Streaming\Kernel\ApiKey::isoTime(0) === null
            && \Streaming\Kernel\ApiKey::isoTime(1700000000) === '2023-11-14T22:13:20Z',
        'bl10 api key parse/scope/time'
    );

    $bl10Store = StateStore::open($tmp . '/bl10.sqlite');
    $bl10Row = $bl10Store->createApiKey(
        $bl10Issued['id'], '监控脚本', $bl10Issued['prefix'], $bl10Issued['hash'], ['channels:read'], null, 'test'
    );
    $bl10StoredRow = $bl10Store->getApiKey($bl10Issued['id']);
    $bl10PublicRow = \Streaming\Kernel\ApiKey::publicRow($bl10StoredRow ?? []);
    check(
        ($bl10StoredRow['secret_hash'] ?? '') === $bl10Issued['hash']
            && !str_contains((string)json_encode($bl10Row), $bl10Issued['key'])
            && !array_key_exists('secret_hash', $bl10PublicRow)
            && ($bl10PublicRow['prefix'] ?? '') === $bl10Issued['prefix']
            && ($bl10PublicRow['status'] ?? '') === 'active'
            && $bl10Store->countActiveApiKeys() === 1,
        'bl10 store keeps hash, public row omits secret'
    );
    $bl10Rotated = \Streaming\Kernel\ApiKey::issue($bl10Issued['id']);
    $bl10Store->rotateApiKey($bl10Issued['id'], $bl10Rotated['prefix'], $bl10Rotated['hash'], null, true);
    $bl10AfterRotate = $bl10Store->getApiKey($bl10Issued['id']);
    check(
        ($bl10AfterRotate['secret_hash'] ?? '') === $bl10Rotated['hash']
            && ($bl10AfterRotate['prefix'] ?? '') === $bl10Rotated['prefix']
            && ($bl10AfterRotate['secret_hash'] ?? '') !== $bl10Issued['hash'],
        'bl10 store rotate replaces hash/prefix'
    );
    $bl10Store->touchApiKeyLastUsed($bl10Issued['id'], 1700000000);
    check((int)($bl10Store->getApiKey($bl10Issued['id'])['last_used_at'] ?? 0) === 1700000000, 'bl10 store last used');
    $bl10Store->revokeApiKey($bl10Issued['id'], 1700000001);
    check(
        \Streaming\Kernel\ApiKey::status($bl10Store->getApiKey($bl10Issued['id']) ?? []) === 'revoked'
            && $bl10Store->countActiveApiKeys() === 0,
        'bl10 store revoke'
    );
    $bl10ExpId = bin2hex(random_bytes(4));
    $bl10ExpIssued = \Streaming\Kernel\ApiKey::issue($bl10ExpId);
    $bl10Store->createApiKey(
        $bl10ExpId, '已过期', $bl10ExpIssued['prefix'], $bl10ExpIssued['hash'], ['channels:read'], time() - 10, 'test'
    );
    check(
        \Streaming\Kernel\ApiKey::status($bl10Store->getApiKey($bl10ExpId) ?? []) === 'expired'
            && $bl10Store->countActiveApiKeys() === 0,
        'bl10 expired key not active'
    );
    $bl10Store->deleteApiKey($bl10ExpId);
    check($bl10Store->getApiKey($bl10ExpId) === null, 'bl10 store delete');

    // 控制面动作：创建/轮换/吊销/删除、校验、上限，审计不含明文。
    $bl10Ctrl = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19990', $bl10Store, $engine, $supervisor, $context, $tokenCtrlCfg, null, null
    );
    $bl10CreateResp = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-create', 'actor' => 'web:admin', 'action' => 'apikey.create',
        'payload' => ['name' => '监控脚本', 'scopes' => ['channels:read'], 'expires_in_days' => 30, 'created_by' => 'web:admin'],
    ]);
    $bl10CreateData = is_array($bl10CreateResp['data'] ?? null) ? $bl10CreateResp['data'] : [];
    $bl10CreatedKey = (string)($bl10CreateData['key'] ?? '');
    $bl10CreatedId = (string)($bl10CreateData['api_key']['id'] ?? '');
    check(
        ($bl10CreateResp['ok'] ?? false) === true
            && preg_match('/^tva_' . $bl10CreatedId . '_[a-f0-9]{64}$/', $bl10CreatedKey) === 1
            && !str_contains((string)json_encode($bl10CreateResp['data'] ?? []), 'secret_hash')
            && ($bl10CreateData['api_key']['scopes'] ?? []) === ['channels:read']
            && ($bl10CreateData['api_key']['expires_at'] ?? null) !== null,
        'bl10 control create key returns one-time secret'
    );
    $bl10CtrlRow = $bl10Store->getApiKey($bl10CreatedId);
    $bl10CreateExpiry = (int)($bl10CtrlRow['expires_at'] ?? 0);
    check(
        ($bl10CtrlRow['secret_hash'] ?? '') === hash('sha256', $bl10CreatedKey)
            && !str_contains((string)json_encode($bl10CtrlRow), $bl10CreatedKey)
            && ($bl10CtrlRow['created_by'] ?? '') === 'web:admin'
            && $bl10CreateExpiry > time(),
        'bl10 control create stores hash only'
    );
    $bl10CtrlRotate = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-rotate', 'actor' => 'web:admin', 'action' => 'apikey.rotate',
        'payload' => ['id' => $bl10CreatedId],
    ]);
    $bl10CtrlNewKey = (string)($bl10CtrlRotate['data']['key'] ?? '');
    check(
        ($bl10CtrlRotate['ok'] ?? false) === true
            && $bl10CtrlNewKey !== ''
            && $bl10CtrlNewKey !== $bl10CreatedKey
            && preg_match('/^tva_' . $bl10CreatedId . '_/', $bl10CtrlNewKey) === 1
            && ($bl10Store->getApiKey($bl10CreatedId)['secret_hash'] ?? '') === hash('sha256', $bl10CtrlNewKey)
            && ($bl10Store->getApiKey($bl10CreatedId)['secret_hash'] ?? '') !== hash('sha256', $bl10CreatedKey),
        'bl10 control rotate invalidates old secret'
    );
    check(
        (int)($bl10Store->getApiKey($bl10CreatedId)['expires_at'] ?? 0) === $bl10CreateExpiry,
        'bl10 control rotate without expiry preserves expires_at'
    );
    $bl10RotateExtend = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-rotate-extend', 'actor' => 'web:admin', 'action' => 'apikey.rotate',
        'payload' => ['id' => $bl10CreatedId, 'expires_in_days' => 10],
    ]);
    $bl10ExtendedExpiry = (int)($bl10Store->getApiKey($bl10CreatedId)['expires_at'] ?? 0);
    $bl10ExtendKey = (string)($bl10RotateExtend['data']['key'] ?? '');
    check(
        ($bl10RotateExtend['ok'] ?? false) === true
            && $bl10ExtendedExpiry > time()
            && $bl10ExtendedExpiry <= time() + 10 * 86400 + 5
            && $bl10ExtendedExpiry !== $bl10CreateExpiry,
        'bl10 control rotate with new expiry updates expires_at'
    );
    $bl10RotateZero = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-rotate-zero', 'actor' => 'web:admin', 'action' => 'apikey.rotate',
        'payload' => ['id' => $bl10CreatedId, 'expires_in_days' => 0],
    ]);
    $bl10ZeroKey = (string)($bl10RotateZero['data']['key'] ?? '');
    check(
        ($bl10RotateZero['ok'] ?? false) === true
            && $bl10ExtendKey !== '' && $bl10ZeroKey !== ''
            && (int)($bl10Store->getApiKey($bl10CreatedId)['expires_at'] ?? 0) === $bl10ExtendedExpiry,
        'bl10 control rotate with 0 keeps existing expiry'
    );
    // 已过期 Key 轮换：未提供新有效期拒绝（不静默清除/延长），提供后成功。
    $bl10Exp2Id = bin2hex(random_bytes(4));
    $bl10Exp2 = \Streaming\Kernel\ApiKey::issue($bl10Exp2Id);
    $bl10Store->createApiKey(
        $bl10Exp2Id, '已过期轮换', $bl10Exp2['prefix'], $bl10Exp2['hash'], ['channels:read'], time() - 60, 'test'
    );
    $bl10RotateExpiredNoExpiry = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-rotate-expired', 'actor' => 'web:admin', 'action' => 'apikey.rotate',
        'payload' => ['id' => $bl10Exp2Id],
    ]);
    $bl10RotateExpiredWithExpiry = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-rotate-expired-new', 'actor' => 'web:admin', 'action' => 'apikey.rotate',
        'payload' => ['id' => $bl10Exp2Id, 'expires_in_days' => 5],
    ]);
    check(
        ($bl10RotateExpiredNoExpiry['code'] ?? '') === 'apikey.expiry_invalid'
            && ($bl10RotateExpiredNoExpiry['status'] ?? 0) === 422
            && str_contains((string)($bl10RotateExpiredNoExpiry['message'] ?? ''), '已过期 Key 轮换必须提供新的有效期')
            && ($bl10RotateExpiredWithExpiry['ok'] ?? false) === true
            && (int)($bl10Store->getApiKey($bl10Exp2Id)['expires_at'] ?? 0) > time(),
        'bl10 control expired key rotate requires new expiry'
    );
    $bl10Store->deleteApiKey($bl10Exp2Id);
    // 名称长度统一为 1–60：60 通过、61 拒绝。
    $bl10Name60 = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-name60', 'actor' => 'web:admin', 'action' => 'apikey.create',
        'payload' => ['name' => str_repeat('a', 60)],
    ]);
    $bl10Name61 = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-name61', 'actor' => 'web:admin', 'action' => 'apikey.create',
        'payload' => ['name' => str_repeat('a', 61)],
    ]);
    check(
        ($bl10Name60['ok'] ?? false) === true
            && ($bl10Name61['code'] ?? '') === 'apikey.name_invalid'
            && ($bl10Name61['status'] ?? 0) === 422
            && str_contains((string)($bl10Name61['message'] ?? ''), '60'),
        'bl10 control name length 60/61'
    );
    if (($bl10Name60['ok'] ?? false) === true) {
        $bl10Store->deleteApiKey((string)($bl10Name60['data']['api_key']['id'] ?? ''));
    }
    $bl10AuditBefore = (int)$bl10Store->pdo()->query('SELECT COUNT(*) FROM control_audit')->fetchColumn();
    $bl10Touch = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-touch', 'actor' => 'apikey:' . $bl10CreatedId, 'action' => 'apikey.touch',
        'payload' => ['id' => $bl10CreatedId],
    ]);
    $bl10AuditAfter = (int)$bl10Store->pdo()->query('SELECT COUNT(*) FROM control_audit')->fetchColumn();
    check(
        ($bl10Touch['ok'] ?? false) === true
            && (int)($bl10Store->getApiKey($bl10CreatedId)['last_used_at'] ?? 0) > 0
            && $bl10AuditAfter === $bl10AuditBefore,
        'bl10 control touch updates last_used without audit'
    );
    // 控制面不可达：API Key 鉴权快速降级（touch 失败不阻塞、不改变鉴权结果）。
    $bl10NoCtrlKernel = new \Streaming\Http\HttpKernel(
        $tokenCtrlCfg, $bl10Store, $engine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:1'), $context, null, null
    );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $bl10ZeroKey;
    $bl10PrincipalMethod = new ReflectionMethod($bl10NoCtrlKernel, 'resolvePrincipal');
    $bl10TouchStart = microtime(true);
    $bl10Principal = (string)$bl10PrincipalMethod->invoke($bl10NoCtrlKernel);
    $bl10TouchElapsed = microtime(true) - $bl10TouchStart;
    unset($_SERVER['HTTP_AUTHORIZATION']);
    check(
        $bl10ZeroKey !== '' && $bl10Principal === 'apikey' && $bl10TouchElapsed < 3.0,
        'bl10 api key auth tolerates touch failure',
        'principal=' . $bl10Principal . ' elapsed=' . round($bl10TouchElapsed, 3)
    );
    // 填满上限后拒绝创建（上限 50 个有效 Key）。
    $bl10Fill = $bl10Store->countActiveApiKeys();
    for ($bl10i = $bl10Fill; $bl10i < \Streaming\Kernel\ApiKey::MAX_KEYS; $bl10i++) {
        $bl10FillIssued = \Streaming\Kernel\ApiKey::issue();
        $bl10Store->createApiKey(
            $bl10FillIssued['id'], '填充 ' . $bl10i, $bl10FillIssued['prefix'], $bl10FillIssued['hash'],
            ['channels:read'], null, 'test'
        );
    }
    $bl10LimitResp = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-limit', 'actor' => 'web:admin', 'action' => 'apikey.create',
        'payload' => ['name' => '超限'],
    ]);
    check(
        ($bl10LimitResp['code'] ?? '') === 'apikey.limit' && ($bl10LimitResp['status'] ?? 0) === 422,
        'bl10 control key limit enforced'
    );
    // 有效 Key 已满 50 时，轮换已过期 Key 并赋予新有效期不得突破上限。
    $bl10Exp3Id = bin2hex(random_bytes(4));
    $bl10Exp3 = \Streaming\Kernel\ApiKey::issue($bl10Exp3Id);
    $bl10Store->createApiKey(
        $bl10Exp3Id, '已过期上限', $bl10Exp3['prefix'], $bl10Exp3['hash'], ['channels:read'], time() - 60, 'test'
    );
    $bl10LimitRotate = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-limit-rotate', 'actor' => 'web:admin', 'action' => 'apikey.rotate',
        'payload' => ['id' => $bl10Exp3Id, 'expires_in_days' => 5],
    ]);
    check(
        ($bl10LimitRotate['code'] ?? '') === 'apikey.limit'
            && ($bl10LimitRotate['status'] ?? 0) === 422
            && $bl10Store->countActiveApiKeys() === \Streaming\Kernel\ApiKey::MAX_KEYS,
        'bl10 control rotate expired key cannot exceed limit'
    );
    $bl10Store->deleteApiKey($bl10Exp3Id);
    $bl10BadName = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-badname', 'actor' => 'web:admin', 'action' => 'apikey.create',
        'payload' => ['name' => '   '],
    ]);
    $bl10BadScope = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-badscope', 'actor' => 'web:admin', 'action' => 'apikey.create',
        'payload' => ['name' => 'x', 'scopes' => ['admin']],
    ]);
    $bl10BadExpiry = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-badexpiry', 'actor' => 'web:admin', 'action' => 'apikey.create',
        'payload' => ['name' => 'x', 'expires_in_days' => 4000],
    ]);
    check(
        ($bl10BadName['code'] ?? '') === 'apikey.name_invalid'
            && ($bl10BadScope['code'] ?? '') === 'apikey.scope_invalid'
            && ($bl10BadExpiry['code'] ?? '') === 'apikey.expiry_invalid',
        'bl10 control validates name/scope/expiry'
    );
    $bl10RevokeResp = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-revoke', 'actor' => 'web:admin', 'action' => 'apikey.revoke',
        'payload' => ['id' => $bl10CreatedId],
    ]);
    $bl10RotateRevoked = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-rotate-revoked', 'actor' => 'web:admin', 'action' => 'apikey.rotate',
        'payload' => ['id' => $bl10CreatedId],
    ]);
    check(
        ($bl10RevokeResp['ok'] ?? false) === true
            && ($bl10RevokeResp['data']['api_key']['status'] ?? '') === 'revoked'
            && ($bl10RotateRevoked['code'] ?? '') === 'apikey.revoked'
            && ($bl10RotateRevoked['status'] ?? 0) === 409,
        'bl10 control revoke blocks rotate'
    );
    $bl10DeleteResp = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-delete', 'actor' => 'web:admin', 'action' => 'apikey.delete',
        'payload' => ['id' => $bl10CreatedId],
    ]);
    $bl10DeleteMissing = $bl10Ctrl->handle([
        'request_id' => 'req-bl10-delete-missing', 'actor' => 'web:admin', 'action' => 'apikey.delete',
        'payload' => ['id' => $bl10CreatedId],
    ]);
    check(
        ($bl10DeleteResp['ok'] ?? false) === true
            && $bl10Store->getApiKey($bl10CreatedId) === null
            && ($bl10DeleteMissing['code'] ?? '') === 'apikey.not_found',
        'bl10 control delete and not found'
    );
    $bl10AuditPlain = 0;
    foreach ($bl10Store->pdo()->query("SELECT action, detail FROM control_audit WHERE action LIKE 'apikey.%'")->fetchAll() as $bl10AuditRow) {
        $detail = (string)($bl10AuditRow['detail'] ?? '');
        if (preg_match('/tva_[a-f0-9]{8}_[a-f0-9]{64}/', $detail) === 1) {
            $bl10AuditPlain++;
        }
    }
    $bl10DbDump = (string)json_encode($bl10Store->pdo()->query('SELECT * FROM api_keys')->fetchAll());
    check(
        $bl10AuditPlain === 0
            && preg_match('/tva_[a-f0-9]{8}_[a-f0-9]{64}/', $bl10DbDump) !== 1,
        'bl10 control audit and key table contain no key plaintext'
    );

    // OpenAPI 与「API 与集成」页面渲染。
    $bl10Spec = \Streaming\Kernel\ApiOpenApi::build('1.0.3');
    $bl10SpecJson = (string)json_encode($bl10Spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $bl10StateEnum = $bl10Spec['components']['schemas']['ChannelSummary']['properties']['observed_state']['enum'] ?? [];
    $bl10SecuritySchemes = $bl10Spec['components']['securitySchemes'] ?? [];
    check(
        ($bl10Spec['openapi'] ?? '') === '3.0.3'
            && ($bl10Spec['info']['version'] ?? '') === '1.0.3'
            && isset($bl10Spec['paths']['/channels']['get'])
            && isset($bl10Spec['components']['schemas']['ChannelSummary'])
            && ($bl10Spec['servers'][0]['url'] ?? '') === '/admin/api/v1'
            && in_array('PENDING', $bl10StateEnum, true)
            && (($bl10SecuritySchemes['bearerAuth']['scheme'] ?? '') === 'bearer')
            && (($bl10SecuritySchemes['apiKeyAuth']['type'] ?? '') === 'apiKey')
            && (($bl10SecuritySchemes['apiKeyAuth']['in'] ?? '') === 'header')
            && (($bl10SecuritySchemes['apiKeyAuth']['name'] ?? '') === 'X-API-Token')
            && (($bl10SecuritySchemes['cookieAuth']['in'] ?? '') === 'cookie')
            && (($bl10SecuritySchemes['cookieAuth']['name'] ?? '') === 'tva_admin')
            && isset($bl10Spec['security'][1]['apiKeyAuth'], $bl10Spec['security'][2]['cookieAuth'])
            && str_contains($bl10SpecJson, 'summary 契约')
            && str_contains($bl10SpecJson, 'legacy')
            && !str_contains($bl10SpecJson, 'test-token')
            && !str_contains($bl10SpecJson, 'dev-token')
            && !str_contains($bl10SpecJson, 'http://')
            && !str_contains($bl10SpecJson, 'https://'),
        'bl10 openapi spec has stable contract, auth schemes, PENDING and no secrets/domains'
    );
    $bl10ViewHtml = \Streaming\Http\View::apiPage([
        'api_keys' => [
            \Streaming\Kernel\ApiKey::publicRow($bl10CtrlRow ?? []),
            [
                'id' => 'deadbeef', 'name' => '旧 Key', 'prefix' => 'tva_deadbeef_1234',
                'scopes' => ['channels:read'], 'status' => 'revoked',
                'created_at' => '2026-12-30T00:00:00Z', 'expires_at' => null,
                'last_used_at' => null, 'revoked_at' => '2026-12-30T01:00:00Z', 'created_by' => 'web:admin',
            ],
        ],
        'limit' => \Streaming\Kernel\ApiKey::MAX_KEYS,
        'active' => 1,
        'api_token' => ['source' => 'file'],
        'app_version' => '1.0.3',
        'http_port' => 18100,
        'https_port' => 18443,
    ], $viewCtx);
    $bl10OldHash = (string)($bl10CtrlRow['secret_hash'] ?? '');
    check(
        str_contains($bl10ViewHtml, 'API Key 管理')
            && str_contains($bl10ViewHtml, 'API 文档')
            && str_contains($bl10ViewHtml, '/admin/api/v1/openapi.json')
            && str_contains($bl10ViewHtml, 'channels:read')
            && str_contains($bl10ViewHtml, 'GET /admin/api/v1/channels')
            && str_contains($bl10ViewHtml, '401')
            && str_contains($bl10ViewHtml, '403')
            && str_contains($bl10ViewHtml, '422')
            && str_contains($bl10ViewHtml, 'href="/system/api"')
            && str_contains($bl10ViewHtml, 'data-api-tab="keys"')
            && str_contains($bl10ViewHtml, 'data-api-tab="docs"')
            && str_contains($bl10ViewHtml, 'data-api-panel="keys"')
            && str_contains($bl10ViewHtml, 'data-api-panel="docs"')
            && !str_contains($bl10ViewHtml, 'data-action="rotate-token"')
            && str_contains($bl10ViewHtml, 'href="/system"')
            && str_contains($bl10ViewHtml, 'data-action="api-key-create"')
            && str_contains($bl10ViewHtml, 'data-action="api-key-rotate"')
            && str_contains($bl10ViewHtml, 'data-action="api-key-revoke"')
            && str_contains($bl10ViewHtml, 'data-action="api-key-delete"')
            && str_contains($bl10ViewHtml, 'PENDING'),
        'bl10 api page renders key management, docs and actions'
    );
    check(
        !str_contains($bl10ViewHtml, $bl10CreatedKey)
            && !str_contains($bl10ViewHtml, $bl10CtrlNewKey)
            && ($bl10OldHash === '' || !str_contains($bl10ViewHtml, $bl10OldHash)),
        'bl10 api page never echoes key plaintext or hash'
    );
    $bl10AppJs = (string)@file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($bl10AppJs, 'data-action="api-key-create"')
            && str_contains($bl10AppJs, 'data-action="api-key-rotate"')
            && str_contains($bl10AppJs, 'data-action="api-key-revoke"')
            && str_contains($bl10AppJs, 'data-action="api-key-delete"')
            && str_contains($bl10AppJs, 'data-api-tab')
            && str_contains($bl10AppJs, '/api/v1/system/api-keys')
            && str_contains($bl10AppJs, 'api-key-secret')
            && str_contains($bl10AppJs, 'window.prompt')
            && str_contains($bl10AppJs, 'expires_in_days'),
        'bl10 app.js wires api key management and tabs'
    );

    // ===== 2026-12-31（1.0.5）：预览图生成配置、手动清理、停止/删除清理 =====
    $pv105Root = $tmp . '/pv105';
    foreach (['/config', '/tvlist', '/logs', '/media', '/state'] as $pv105Dir) {
        @mkdir($pv105Root . $pv105Dir, 0700, true);
    }
    $pv105Store = StateStore::open($pv105Root . '/state/transcoder.sqlite');
    $pv105Cfg = $controlConfig;
    $pv105Cfg['paths'] = [
        'root' => $root,
        'config' => $pv105Root . '/config',
        'encoding_params' => $root . '/config/encoding-params',
        'tvlist' => $pv105Root . '/tvlist',
        'logs' => $pv105Root . '/logs',
        'media' => $pv105Root . '/media',
        'state' => $pv105Root . '/state/transcoder.sqlite',
        'socket' => '',
    ];
    // 固定 tmpfs 探测到不存在的 procMounts，避免宿主可写 /run/user 等 tmpfs 影响 follow 默认目录断言。
    $pv105Cfg['storage'] = [
        'tmpfs' => ['procMounts' => $pv105Root . '/no-proc-mounts', 'serviceRoot' => 'tva-pv105', 'preferMount' => ''],
        'memorySweepSeconds' => 15,
        'memoryHotInterval' => 1,
    ];
    $pv105Ctx = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: $pv105Cfg['paths'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        storage: $pv105Cfg['storage'],
    );
    $pv105Sup = new \Streaming\Kernel\Supervisor($pv105Store, new \Streaming\Infrastructure\ProcessBackend($pv105Root . '/logs', $pv105Root . '/media'));
    $pv105Engine = new \Streaming\Kernel\ReconcileEngine(
        store: $pv105Store,
        loader: new ConfigLoader(),
        planner: $planner,
        preflight: new PreflightRunner(),
        supervisor: $pv105Sup,
        context: $pv105Ctx,
        tvlistDir: $pv105Root . '/tvlist',
        skipPreflight: true,
    );
    $pv105Ctrl = new \Streaming\Control\ControlServer('tcp://127.0.0.1:19989', $pv105Store, $pv105Engine, $pv105Sup, $pv105Ctx, $pv105Cfg, null, null);

    check(
        \Streaming\Kernel\PreviewPaths::retentionSeconds([]) === 21600
            && \Streaming\Kernel\PreviewPaths::retentionSeconds(['preview' => ['retention' => 'off']]) === 0
            && \Streaming\Kernel\PreviewPaths::retentionSeconds(['preview' => ['retention' => '0']]) === 0
            && \Streaming\Kernel\PreviewPaths::retentionSeconds(['preview' => ['retention' => '30s']]) === 30
            && \Streaming\Kernel\PreviewPaths::retentionSeconds(['preview' => ['retention' => '2h']]) === 7200
            && \Streaming\Kernel\PreviewPaths::retentionSeconds(['preview' => ['retention' => 'bogus']]) === 21600,
        '1.0.5 preview retention parsing'
    );

    // 单目录清理：只删过期图片、保留未过期/非图片/子目录/符号链接、雪碧图每扩展名保留最新一份。
    $pv105CleanDir = $pv105Root . '/clean-dir';
    @mkdir($pv105CleanDir . '/sub', 0700, true);
    $pv105Outside = $pv105Root . '/outside.jpg';
    file_put_contents($pv105Outside, 'OUTSIDE-IMG');
    @touch($pv105Outside, time() - 7200);
    file_put_contents($pv105CleanDir . '/old.jpg', 'old');
    @touch($pv105CleanDir . '/old.jpg', time() - 7200);
    file_put_contents($pv105CleanDir . '/fresh.jpg', 'fresh');
    file_put_contents($pv105CleanDir . '/notes.txt', 'keep');
    @touch($pv105CleanDir . '/notes.txt', time() - 7200);
    file_put_contents($pv105CleanDir . '/sub/old.jpg', 'sub');
    @touch($pv105CleanDir . '/sub/old.jpg', time() - 7200);
    @symlink($pv105Outside, $pv105CleanDir . '/link.jpg');
    file_put_contents($pv105CleanDir . '/sprite.jpg', 'newest-sprite');
    @touch($pv105CleanDir . '/sprite.jpg', time() - 7200);
    file_put_contents($pv105CleanDir . '/sprite_old.jpg', 'old-sprite');
    @touch($pv105CleanDir . '/sprite_old.jpg', time() - 7200);
    $pv105Cleanup = new \Streaming\Infrastructure\CleanupManager($pv105Store);
    $pv105First = $pv105Cleanup->cleanPreviewDirectory($pv105CleanDir, 3600);
    $pv105FirstFiles = $pv105First['files'];
    sort($pv105FirstFiles);
    check(
        $pv105First['deleted'] === 2
            && $pv105FirstFiles === ['old.jpg', 'sprite_old.jpg']
            && !is_file($pv105CleanDir . '/old.jpg')
            && is_file($pv105CleanDir . '/fresh.jpg')
            && is_file($pv105CleanDir . '/notes.txt')
            && is_file($pv105CleanDir . '/sub/old.jpg')
            && is_link($pv105CleanDir . '/link.jpg')
            && is_file($pv105Outside)
            && is_file($pv105CleanDir . '/sprite.jpg'),
        '1.0.5 cleanPreviewDirectory deletes expired images only',
        json_encode($pv105First)
    );
    $pv105Ignore = $pv105Cleanup->cleanPreviewDirectory($pv105CleanDir, 3600, null, true, true);
    check(
        $pv105Ignore['deleted'] === 1 && !is_file($pv105CleanDir . '/fresh.jpg') && is_file($pv105CleanDir . '/sprite.jpg')
            && is_file($pv105CleanDir . '/notes.txt') && is_file($pv105CleanDir . '/sub/old.jpg'),
        '1.0.5 cleanPreviewDirectory ignore retention keeps newest sprite'
    );
    $pv105Purge = $pv105Cleanup->cleanPreviewDirectory($pv105CleanDir, 3600, null, true, false);
    check(
        $pv105Purge['deleted'] === 1 && !is_file($pv105CleanDir . '/sprite.jpg') && is_file($pv105CleanDir . '/notes.txt'),
        '1.0.5 cleanPreviewDirectory purge removes all images incl sprite'
    );
    check($pv105Cleanup->cleanPreviewDirectory($pv105CleanDir, 0)['deleted'] === 0, '1.0.5 cleanPreviewDirectory retention 0 no-op');

    // 目录解析优先级与共享判断（PreviewPaths）。
    $pv105ExpDir = $pv105Root . '/exp-prev';
    $pv105HlsDir = $pv105Root . '/exp-hls';
    $pv105MemDir = $pv105Root . '/media/preview/pvexpid';
    $pv105LegacyDir = $pv105Root . '/media/pvexp/preview';
    foreach ([$pv105ExpDir, $pv105HlsDir . '/preview', $pv105MemDir, $pv105LegacyDir] as $pv105PathDir) {
        @mkdir($pv105PathDir, 0700, true);
    }
    $pv105DataExplicit = ['preview' => ['path' => $pv105ExpDir], 'outputs' => [['type' => 'hls', 'path' => $pv105HlsDir]]];
    $pv105DataMemory = ['outputs' => [['type' => 'hls', 'path' => '', 'storage' => ['mode' => 'memory']]]];
    $pv105DataHls = ['outputs' => [['type' => 'hls', 'path' => $pv105HlsDir]]];
    $pv105DataLegacy = ['outputs' => [['type' => 'hls', 'path' => $pv105Root . '/media/no-such-hls']]];
    check(
        \Streaming\Kernel\PreviewPaths::resolveImageDir('pvexp', 'pvexpid', $pv105DataExplicit, [], $pv105Root . '/media') === $pv105ExpDir
            && \Streaming\Kernel\PreviewPaths::resolveImageDir('pvexp', 'pvexpid', $pv105DataMemory, [], $pv105Root . '/media') === $pv105MemDir
            && \Streaming\Kernel\PreviewPaths::resolveImageDir('pvexp', 'pvexpid', $pv105DataHls, [], $pv105Root . '/media') === $pv105HlsDir . '/preview'
            && \Streaming\Kernel\PreviewPaths::resolveImageDir('pvexp', 'pvexpid', $pv105DataLegacy, [], $pv105Root . '/media') === $pv105LegacyDir,
        '1.0.5 preview image dir resolution order'
    );

    // 辅助：在 pv105 根下建频道配置（含 hls 输出目录与可选额外配置行）。
    $pv105Make = static function (string $name, string $extra = '', bool $withPreviewDir = true) use ($pv105Root, $pv105Store): string {
        $hlsDir = $pv105Root . '/media/' . $name;
        if ($withPreviewDir) {
            @mkdir($hlsDir . '/preview', 0700, true);
        } else {
            @mkdir($hlsDir, 0700, true);
        }
        $raw = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
            . "#outputs.0.path {$hlsDir}\n" . $extra;
        file_put_contents($pv105Root . '/tvlist/' . $name . '.tvlist', $raw);
        $pv105Store->upsertChannel($name, 'transcode', md5($raw), false);
        return $hlsDir;
    };

    // 手动清理：过期删除、未过期保留、事件无法明文（无密钥）且 reason=manual。
    $pv105ManHls = $pv105Make('pvman', "#preview.retention 1h\n");
    file_put_contents($pv105ManHls . '/preview/old.jpg', 'old');
    @touch($pv105ManHls . '/preview/old.jpg', time() - 7200);
    file_put_contents($pv105ManHls . '/preview/fresh.jpg', 'fresh');
    file_put_contents($pv105ManHls . '/preview/notes.txt', 'keep');
    $pv105CleanResp = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-clean', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvman'],
    ]);
    $pv105CleanData = is_array($pv105CleanResp['data'] ?? null) ? $pv105CleanResp['data'] : [];
    check(
        ($pv105CleanResp['ok'] ?? false) === true
            && ($pv105CleanData['deleted'] ?? -1) === 1
            && ($pv105CleanData['bytes'] ?? 0) > 0
            && ($pv105CleanData['retention'] ?? 0) === 3600
            && ($pv105CleanData['reason'] ?? '') === 'cleaned'
            && ($pv105CleanData['deleted_files'] ?? []) === ['old.jpg']
            && !is_file($pv105ManHls . '/preview/old.jpg')
            && is_file($pv105ManHls . '/preview/fresh.jpg')
            && is_file($pv105ManHls . '/preview/notes.txt'),
        '1.0.5 preview.cleanup deletes expired images only',
        json_encode($pv105CleanData)
    );
    $pv105CleanEvents = array_values(array_filter(
        $pv105Store->listEvents('pvman', 50),
        static fn (array $e): bool => (string)($e['kind'] ?? '') === 'storage.preview_sweep'
    ));
    check(
        count($pv105CleanEvents) === 1
            && str_contains((string)($pv105CleanEvents[0]['detail'] ?? ''), 'reason=manual')
            && str_contains((string)($pv105CleanEvents[0]['detail'] ?? ''), 'deleted=1'),
        '1.0.5 preview.cleanup writes sweep event with reason'
    );
    $pv105CleanAgain = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-clean2', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvman'],
    ]);
    check(($pv105CleanAgain['ok'] ?? false) === true && (int)($pv105CleanAgain['data']['deleted'] ?? -1) === 0, '1.0.5 preview.cleanup idempotent');

    // 保留期 off/0：不删并返回明确原因。
    $pv105OffHls = $pv105Make('pvoff', "#preview.retention off\n");
    file_put_contents($pv105OffHls . '/preview/old.jpg', 'old');
    @touch($pv105OffHls . '/preview/old.jpg', time() - 7200);
    $pv105OffResp = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-off', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvoff'],
    ]);
    check(
        ($pv105OffResp['ok'] ?? false) === true
            && (int)($pv105OffResp['data']['deleted'] ?? -1) === 0
            && ($pv105OffResp['data']['reason'] ?? '') === 'retention_off'
            && is_file($pv105OffHls . '/preview/old.jpg'),
        '1.0.5 preview.cleanup retention off does not delete'
    );

    // 共享显式 preview.path：拒绝清理（409 preview.dir_shared），不误删另一频道图片。
    $pv105SharedDir = $pv105Root . '/shared-prev';
    @mkdir($pv105SharedDir, 0700, true);
    file_put_contents($pv105SharedDir . '/old.jpg', 'old');
    @touch($pv105SharedDir . '/old.jpg', time() - 7200);
    $pv105Make('pvs1', "#preview.path {$pv105SharedDir}\n");
    $pv105Make('pvs2', "#preview.path {$pv105SharedDir}\n");
    $pv105SharedResp = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-shared', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvs1'],
    ]);
    check(
        ($pv105SharedResp['code'] ?? '') === 'preview.dir_shared'
            && ($pv105SharedResp['status'] ?? 0) === 409
            && str_contains((string)($pv105SharedResp['message'] ?? ''), 'pvs2')
            && is_file($pv105SharedDir . '/old.jpg'),
        '1.0.5 preview.cleanup shared dir rejected'
    );
    $pv105SharedWith = \Streaming\Kernel\PreviewPaths::sharedWith(
        'pvs1',
        $pv105SharedDir,
        ['pvs2'],
        static fn (string $n): array => ['preview' => ['path' => $pv105SharedDir]],
        static fn (string $n): string => $n . 'id',
        $pv105Root . '/media'
    );
    check($pv105SharedWith === 'pvs2', '1.0.5 PreviewPaths sharedWith detects shared explicit path');

    // 无预览目录：deleted=0 reason=no_dir（不报错）。
    $pv105Make('pvnodir', '', false);
    $pv105NoDirResp = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-nodir', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvnodir'],
    ]);
    check(
        ($pv105NoDirResp['ok'] ?? false) === true
            && (int)($pv105NoDirResp['data']['deleted'] ?? -1) === 0
            && ($pv105NoDirResp['data']['reason'] ?? '') === 'no_dir',
        '1.0.5 preview.cleanup missing dir returns no_dir'
    );

    // 1.0.5：preview.cleanup 控制审计 detail 记录结果/跳过原因（成功、0 张、无目录、共享拒绝均可核对）。
    $pvAuditRow = static function (string $requestId) use ($pv105Store): array {
        $stmt = $pv105Store->pdo()->prepare('SELECT result, code, detail FROM control_audit WHERE request_id = :r');
        $stmt->execute([':r' => $requestId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : [];
    };
    $pvAuditClean = $pvAuditRow('req-pv105-clean');
    $pvAuditOff = $pvAuditRow('req-pv105-off');
    $pvAuditNoDir = $pvAuditRow('req-pv105-nodir');
    $pvAuditShared = $pvAuditRow('req-pv105-shared');
    check(
        ($pvAuditClean['result'] ?? '') === 'ok'
            && str_contains((string)($pvAuditClean['detail'] ?? ''), 'channel=pvman')
            && str_contains((string)($pvAuditClean['detail'] ?? ''), 'deleted=1')
            && str_contains((string)($pvAuditClean['detail'] ?? ''), 'retention=3600')
            && str_contains((string)($pvAuditClean['detail'] ?? ''), 'reason=cleaned')
            && str_contains((string)($pvAuditClean['detail'] ?? ''), 'bytes=')
            && ($pvAuditOff['result'] ?? '') === 'ok'
            && str_contains((string)($pvAuditOff['detail'] ?? ''), 'deleted=0')
            && str_contains((string)($pvAuditOff['detail'] ?? ''), 'reason=retention_off')
            && str_contains((string)($pvAuditNoDir['detail'] ?? ''), 'reason=no_dir')
            && ($pvAuditShared['result'] ?? '') === 'error'
            && ($pvAuditShared['code'] ?? '') === 'preview.dir_shared'
            && str_contains((string)($pvAuditShared['detail'] ?? ''), 'result=error')
            && str_contains((string)($pvAuditShared['detail'] ?? ''), 'preview.dir_shared'),
        '1.0.5 preview cleanup control audit records outcome detail'
    );

    // 停止频道：清理该频道预览图片（保留目录、HLS 产物不动），重复停止幂等；共享目录跳过。
    $pv105StopHls = $pv105Make('pvstop');
    file_put_contents($pv105StopHls . '/preview/old.jpg', 'old');
    @touch($pv105StopHls . '/preview/old.jpg', time() - 10);
    file_put_contents($pv105StopHls . '/preview/fresh.jpg', 'fresh');
    file_put_contents($pv105StopHls . '/keep.ts', 'HLS');
    $pv105StopResp = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-stop', 'actor' => 'web:admin', 'action' => 'stop',
        'payload' => ['channel' => 'pvstop'],
    ]);
    check(
        ($pv105StopResp['ok'] ?? false) === true
            && (int)($pv105StopResp['data']['preview_cleanup']['deleted'] ?? -1) === 2
            && is_dir($pv105StopHls . '/preview')
            && !is_file($pv105StopHls . '/preview/old.jpg')
            && !is_file($pv105StopHls . '/preview/fresh.jpg')
            && is_file($pv105StopHls . '/keep.ts'),
        '1.0.5 stop cleans channel preview images and keeps dir/hls'
    );
    $pv105StopAgain = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-stop2', 'actor' => 'web:admin', 'action' => 'stop',
        'payload' => ['channel' => 'pvstop'],
    ]);
    check((int)($pv105StopAgain['data']['preview_cleanup']['deleted'] ?? -1) === 0, '1.0.5 stop preview cleanup idempotent');
    $pv105Make('pvst1', "#preview.path {$pv105SharedDir}\n");
    file_put_contents($pv105SharedDir . '/stop.webp', 'IMG');
    $pv105StopShared = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-stop-shared', 'actor' => 'web:admin', 'action' => 'stop',
        'payload' => ['channel' => 'pvst1'],
    ]);
    $pv105StopSharedEvents = array_values(array_filter(
        $pv105Store->listEvents('pvst1', 50),
        static fn (array $e): bool => (string)($e['kind'] ?? '') === 'storage.preview_sweep'
    ));
    check(
        ($pv105StopShared['ok'] ?? false) === true
            && ($pv105StopShared['data']['preview_cleanup']['reason'] ?? '') === 'shared'
            && is_file($pv105SharedDir . '/stop.webp')
            && count($pv105StopSharedEvents) === 1
            && str_contains((string)($pv105StopSharedEvents[0]['detail'] ?? ''), 'skipped=1 reason=shared')
            && str_contains((string)($pv105StopSharedEvents[0]['detail'] ?? ''), 'scope=stop'),
        '1.0.5 stop skips shared preview dir'
    );

    // 删除频道：清理唯一归属预览图片并删空目录；共享路径跳过不误删。
    $pv105DelHls = $pv105Make('pvdel');
    file_put_contents($pv105DelHls . '/preview/old.jpg', 'old');
    file_put_contents($pv105DelHls . '/preview/fresh.jpg', 'fresh');
    file_put_contents($pv105DelHls . '/keep.ts', 'HLS');
    $pv105DelResp = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-del', 'actor' => 'web:admin', 'action' => 'config.delete',
        'payload' => ['channel' => 'pvdel'],
    ]);
    check(
        ($pv105DelResp['ok'] ?? false) === true
            && (int)($pv105DelResp['data']['preview_cleanup']['deleted'] ?? -1) === 2
            && ($pv105DelResp['data']['preview_cleanup']['removed_dir'] ?? false) === true
            && !is_dir($pv105DelHls . '/preview')
            && is_file($pv105DelHls . '/keep.ts'),
        '1.0.5 delete cleans preview images and empty dir',
        json_encode($pv105DelResp['data']['preview_cleanup'] ?? null, JSON_UNESCAPED_UNICODE)
    );
    $pv105Make('pvdel1', "#preview.path {$pv105SharedDir}\n");
    file_put_contents($pv105SharedDir . '/del.png', 'PNG');
    $pv105DelShared = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-del-shared', 'actor' => 'web:admin', 'action' => 'config.delete',
        'payload' => ['channel' => 'pvdel1'],
    ]);
    check(
        ($pv105DelShared['ok'] ?? false) === true
            && ($pv105DelShared['data']['preview_cleanup']['reason'] ?? '') === 'shared'
            && is_file($pv105SharedDir . '/del.png'),
        '1.0.5 delete skips shared preview dir'
    );

    // 对账（desired_state=off）清理：重复对账幂等；共享目录保留。
    $pv105RecHls = $pv105Make('pvrecon');
    file_put_contents($pv105RecHls . '/preview/old.jpg', 'old');
    file_put_contents($pv105RecHls . '/preview/fresh.jpg', 'fresh');
    $pv105RecBefore = $pv105Store->getChannel('pvrecon');
    $pv105RecRun = $pv105Engine->reconcileOnce(0);
    check(
        $pv105RecRun !== null
            && !is_file($pv105RecHls . '/preview/old.jpg')
            && !is_file($pv105RecHls . '/preview/fresh.jpg')
            && is_dir($pv105RecHls . '/preview')
            && is_file($pv105SharedDir . '/old.jpg'),
        '1.0.5 reconcile stops channel and cleans its preview images only'
    );
    $pv105Engine->reconcileOnce(0);
    check(
        !is_file($pv105RecHls . '/preview/old.jpg') && is_dir($pv105RecHls . '/preview'),
        '1.0.5 reconcile preview cleanup idempotent'
    );

    // 自动 sweep 共享目录保护（1.0.5）：被多个频道引用的预览目录自动清理跳过，唯一归属目录仍正常按保留期删除。
    $pvAutoProbe = \Streaming\Kernel\PreviewPaths::sharedDirProbe($pv105Root . '/tvlist', $pv105Root . '/media', $pv105Store);
    $pvAutoCleanup = new \Streaming\Infrastructure\CleanupManager($pv105Store, null, null, $pvAutoProbe);
    // (a) 任务级共享：两个频道的任务指向同一目录（HLS preview 与显式 preview.path same realpath）；无配置探测也应跳过。
    $pvAutoHls = $pv105Root . '/media/auto-hls-shared';
    @mkdir($pvAutoHls . '/preview', 0700, true);
    file_put_contents($pvAutoHls . '/preview/old.jpg', 'task-shared-old');
    @touch($pvAutoHls . '/preview/old.jpg', time() - 7200);
    $pv105Make('pvc1', '');
    $pv105Make('pvc2', "#preview.path {$pvAutoHls}/preview\n");
    $pv105Store->upsertTask('pvc1:main', 'pvc1', 'main', 'on', 'h');
    $pv105Store->updateTask('pvc1:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $pvAutoHls, 'preview_retention' => 3600,
    ]);
    $pv105Store->upsertTask('pvc2:preview', 'pvc2', 'preview', 'on', 'h');
    $pv105Store->updateTask('pvc2:preview', [
        'state' => 'RUNNING', 'output_kind' => 'preview', 'output_target' => $pvAutoHls . '/preview', 'preview_retention' => 3600,
    ]);
    $pvTaskLevelCleanup = new \Streaming\Infrastructure\CleanupManager($pv105Store);
    $pvSweptTaskShared = $pvTaskLevelCleanup->sweepPreviews();
    check(
        $pvSweptTaskShared['deleted'] === 0 && is_file($pvAutoHls . '/preview/old.jpg'),
        '1.0.5 auto preview sweep skips dir shared by tasks',
        json_encode($pvSweptTaskShared)
    );
    // (b) 配置级共享：两个频道共用显式 preview.path，仅其中一个有任务；靠配置探测跳过。
    $pvAutoShared = $pv105Root . '/media/auto-shared';
    @mkdir($pvAutoShared, 0700, true);
    file_put_contents($pvAutoShared . '/old.jpg', 'shared-old');
    @touch($pvAutoShared . '/old.jpg', time() - 7200);
    $pv105Make('pvb1', "#preview.path {$pvAutoShared}\n");
    $pv105Make('pvb2', "#preview.path {$pvAutoShared}\n");
    $pv105Store->upsertTask('pvb1:preview', 'pvb1', 'preview', 'on', 'h');
    $pv105Store->updateTask('pvb1:preview', [
        'state' => 'RUNNING', 'output_kind' => 'preview', 'output_target' => $pvAutoShared, 'preview_retention' => 3600,
    ]);
    $pvSweptShared = $pvAutoCleanup->sweepPreviews();
    check(
        $pvSweptShared['deleted'] === 0 && is_file($pvAutoShared . '/old.jpg'),
        '1.0.5 auto preview sweep skips shared explicit preview.path',
        json_encode($pvSweptShared)
    );
    // (c) 唯一归属目录：自动 sweep 仍按 retention 删除过期图片并保留未过期图片。
    $pvAutoUniqueHls = $pv105Root . '/media/auto-unique';
    @mkdir($pvAutoUniqueHls . '/preview', 0700, true);
    file_put_contents($pvAutoUniqueHls . '/preview/old.jpg', 'old');
    @touch($pvAutoUniqueHls . '/preview/old.jpg', time() - 7200);
    file_put_contents($pvAutoUniqueHls . '/preview/fresh.jpg', 'fresh');
    $pv105Make('pvu1', '');
    $pv105Store->upsertTask('pvu1:main', 'pvu1', 'main', 'on', 'h');
    $pv105Store->updateTask('pvu1:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $pvAutoUniqueHls, 'preview_retention' => 3600,
    ]);
    $pvSweptUnique = $pvAutoCleanup->sweepPreviews();
    check(
        $pvSweptUnique['deleted'] === 1
            && !is_file($pvAutoUniqueHls . '/preview/old.jpg')
            && is_file($pvAutoUniqueHls . '/preview/fresh.jpg')
            && is_file($pvAutoShared . '/old.jpg')
            && is_file($pvAutoHls . '/preview/old.jpg')
            && ($pvSweptUnique['channels'] ?? []) === ['pvu1'],
        '1.0.5 auto preview sweep still cleans unique dir by retention',
        json_encode($pvSweptUnique)
    );

    // 1.0.5：preview.path 文件系统根拒绝；显式 tmpfs 预览目录 off/0 允许、>30m 拒绝（不依赖 /dev/shm 写权限）。
    $pvValBase = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
        . "#outputs.0.path {$pv105Root}/media/val-hls\n#preview.enabled true\n";
    $pvPlanErr = static function (string $extra) use ($pv105Engine, $pvValBase): string {
        try {
            $pv105Engine->planRaw('pv105val', $pvValBase . $extra, false, null);
            return '';
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    };
    $pvRootErr = $pvPlanErr("#preview.path /\n");
    check(
        $pvRootErr !== '' && str_contains($pvRootErr, 'preview.path'),
        '1.0.5 preview.path rejects filesystem root',
        $pvRootErr
    );

    // 1.0.5：词法规范化后拒绝根绕过（/.、/./、//、C:\.、UNC 根），正常绝对路径与 . 中间段保留。
    $pvPathCases = [
        '/' => false,
        '//' => false,
        '///' => false,
        '/.' => false,
        '/./' => false,
        '/./.' => false,
        'C:' => false,
        'C:/' => false,
        'C:\\' => false,
        'C:\\.' => false,
        'C:\\\\.' => false,
        '\\\\server\\share' => false,
        '\\\\server\\share\\' => false,
        '\\\\server' => false,
        '/tmp/./preview' => true,
        '/tmp//preview' => true,
        '/tmp/preview' => true,
        'C:\\tmp\\.\\preview' => true,
        '\\\\server\\share\\sub' => true,
        'relative/path' => false,
        '/tmp/../etc' => false,
        '\\\\server\\share\\..\\x' => false,
        '/' . '' => false,
    ];
    $pvPathWrong = [];
    foreach ($pvPathCases as $pvPath => $pvExpected) {
        $pvActual = \Streaming\Kernel\PreviewPaths::validExplicitPath((string)$pvPath);
        if ($pvActual !== $pvExpected) {
            $pvPathWrong[] = $pvPath . '=' . ($pvActual ? 'true' : 'false');
        }
    }
    check(
        $pvPathWrong === []
            && \Streaming\Kernel\PreviewPaths::normalizeExplicitPath('/tmp/./preview') === '/tmp/preview'
            && \Streaming\Kernel\PreviewPaths::normalizeExplicitPath('/.') === '/'
            && \Streaming\Kernel\PreviewPaths::normalizeExplicitPath('C:\\.') === 'C:\\'
            && \Streaming\Kernel\PreviewPaths::isFilesystemRoot('/')
            && \Streaming\Kernel\PreviewPaths::isFilesystemRoot('C:\\')
            && !\Streaming\Kernel\PreviewPaths::isFilesystemRoot('/tmp'),
        '1.0.5 preview.path root bypass variants rejected and lexical normalization safe',
        json_encode($pvPathWrong, JSON_UNESCAPED_UNICODE)
    );
    $pvBypassErrs = [];
    foreach (['/.', '/./', '//', 'C:\\.', '\\\\server\\share'] as $pvBypass) {
        $pvBypassErrs[$pvBypass] = $pvPlanErr("#preview.path {$pvBypass}\n");
    }
    $pvBypassAllRejected = true;
    foreach ($pvBypassErrs as $pvErr) {
        if ($pvErr === '' || !str_contains($pvErr, 'preview.path')) {
            $pvBypassAllRejected = false;
        }
    }
    $pvDotSegmentErr = $pvPlanErr("#preview.path {$pv105Root}/media/./dot-preview\n");
    check(
        $pvBypassAllRejected && $pvDotSegmentErr === '',
        '1.0.5 preview.path plan rejects root dot bypass and accepts dot segment inside path',
        json_encode(['bypass' => $pvBypassErrs, 'dot' => $pvDotSegmentErr], JSON_UNESCAPED_UNICODE)
    );

    // 1.0.5 防御纵深：realpath 落到文件系统根时解析跳过、清理不删除任何文件。
    $pvRootLink = $pv105Root . '/root-link';
    @symlink('/', $pvRootLink);
    $pvGuardFile = $pv105Root . '/root-guard.jpg';
    file_put_contents($pvGuardFile, 'GUARD');
    $pvRootClean = $pv105Cleanup->cleanPreviewDirectory('/', 3600, null, true, false);
    $pvLinkClean = $pv105Cleanup->cleanPreviewDirectory($pvRootLink, 3600, null, true, false);
    $pvRootResolve = \Streaming\Kernel\PreviewPaths::resolveImageDir(
        'pvguard',
        'pvguardid',
        ['preview' => ['path' => $pvRootLink]],
        [],
        $pv105Root . '/media'
    );
    check(
        ($pvRootClean['deleted'] ?? -1) === 0 && ($pvLinkClean['deleted'] ?? -1) === 0
            && is_file($pvGuardFile)
            && \Streaming\Kernel\PreviewPaths::isFilesystemRoot((string)realpath($pvRootLink)) === true
            && $pvRootResolve === '',
        '1.0.5 cleanup rejects realpath filesystem root and resolution skips it',
        json_encode(['root' => $pvRootClean, 'link' => $pvLinkClean, 'resolve' => $pvRootResolve])
    );
    if (is_dir('/dev/shm') && \Streaming\Infrastructure\StorageGuard::isTmpfs('/dev/shm') === true) {
        $pvTmpfsDir = '/dev/shm/tva-pv105-' . bin2hex(random_bytes(4));
        $pvTmpfsExtra = static fn (string $retention): string => "#preview.path {$pvTmpfsDir}\n#preview.retention {$retention}\n";
        $pvOffErr = $pvPlanErr($pvTmpfsExtra('off'));
        $pvZeroErr = $pvPlanErr($pvTmpfsExtra('0'));
        $pv10Err = $pvPlanErr($pvTmpfsExtra('10m'));
        $pv30Err = $pvPlanErr($pvTmpfsExtra('30m'));
        $pv31Err = $pvPlanErr($pvTmpfsExtra('31m'));
        check(
            $pvOffErr === '' && $pvZeroErr === '' && $pv10Err === '' && $pv30Err === ''
                && $pv31Err !== ''
                && str_contains($pv31Err, 'preview.retention.too_long_for_tmpfs')
                && str_contains($pv31Err, 'off'),
            '1.0.5 tmpfs preview retention allows off/0/30m and rejects 31m',
            json_encode(['off' => $pvOffErr, '0' => $pvZeroErr, '10m' => $pv10Err, '30m' => $pv30Err, '31m' => $pv31Err], JSON_UNESCAPED_UNICODE)
        );
    } else {
        check(true, '1.0.5 tmpfs preview retention tests skipped (no tmpfs /dev/shm)');
    }

    // 1.0.5：共享判定覆盖 follow 默认预览目录（配置解析与任务行；磁盘/内存、有无任务行）；
    // 手动清理/生命周期/自动 sweep 三套均使用同一完整判定，共享时不删除。
    $pvWriteCfg = static function (string $name, string $raw) use ($pv105Root, $pv105Store): void {
        file_put_contents($pv105Root . '/tvlist/' . $name . '.tvlist', $raw);
        $pv105Store->upsertChannel($name, 'transcode', md5($raw), false);
    };
    $pvChannelId = static function (string $name) use ($pv105Store): string {
        $row = $pv105Store->getChannel($name);
        return is_array($row) ? (string)($row['channel_id'] ?? '') : '';
    };
    $pvFollowRaw = static function (string $extra = ''): string {
        return "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
            . "#outputs.0.pathMode follow\n#outputs.0.storage.mode disk\n" . $extra;
    };
    $pvCfgData = static function (string $name) use ($pv105Root): array {
        try {
            return (new ConfigLoader())->loadFile($pv105Root . '/tvlist/' . $name . '.tvlist')->data;
        } catch (\Throwable $e) {
            return [];
        }
    };
    $pvTasksFor = static function (string $name) use ($pv105Store): array {
        return $pv105Store->listTasks($name);
    };
    $pvIdFor = static function (string $name) use ($pvChannelId): string {
        return $pvChannelId($name);
    };
    $pvMediaRoot = $pv105Root . '/media';
    // (a) follow 磁盘默认目录（无任务行）：B 使用 pathMode=follow，A 的 preview.path 指向 B 默认预览目录。
    $pvWriteCfg('pvf1', $pvFollowRaw());
    $pvFollowId = $pvChannelId('pvf1');
    $pvFollowDiskDir = $pvMediaRoot . '/hls/' . $pvFollowId . '/preview';
    @mkdir($pvFollowDiskDir, 0700, true);
    file_put_contents($pvFollowDiskDir . '/old.jpg', 'follow-disk');
    @touch($pvFollowDiskDir . '/old.jpg', time() - 7200);
    $pv105Make('pvfa', "#preview.path {$pvFollowDiskDir}\n");
    $pvFollowSettings = \Streaming\Kernel\PreviewPaths::publishSettingsFor($pv105Cfg);
    $pvFollowShared = \Streaming\Kernel\PreviewPaths::sharedWith(
        'pvfa',
        $pvFollowDiskDir,
        ['pvf1'],
        $pvCfgData,
        $pvIdFor,
        $pvMediaRoot,
        $pv105Cfg,
        $pvFollowSettings,
        $pvTasksFor
    );
    check($pvFollowShared === 'pvf1', '1.0.5 sharedWith detects follow disk default preview dir', $pvFollowShared);
    $pvFollowClean = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-follow-manual', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvfa'],
    ]);
    check(
        ($pvFollowClean['code'] ?? '') === 'preview.dir_shared' && is_file($pvFollowDiskDir . '/old.jpg'),
        '1.0.5 manual cleanup rejects shared follow default dir',
        json_encode($pvFollowClean, JSON_UNESCAPED_UNICODE)
    );
    $pvFollowStop = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-follow-stop', 'actor' => 'web:admin', 'action' => 'stop',
        'payload' => ['channel' => 'pvfa'],
    ]);
    $pvFollowStopEvents = array_values(array_filter(
        $pv105Store->listEvents('pvfa', 50),
        static fn (array $e): bool => (string)($e['kind'] ?? '') === 'storage.preview_sweep'
    ));
    check(
        ($pvFollowStop['ok'] ?? false) === true
            && ($pvFollowStop['data']['preview_cleanup']['reason'] ?? '') === 'shared'
            && is_file($pvFollowDiskDir . '/old.jpg')
            && count($pvFollowStopEvents) >= 1
            && str_contains((string)($pvFollowStopEvents[0]['detail'] ?? ''), 'scope=stop'),
        '1.0.5 lifecycle cleanup skips shared follow default dir',
        json_encode($pvFollowStop['data']['preview_cleanup'] ?? null, JSON_UNESCAPED_UNICODE)
    );
    // (b) 已解析任务行：B 的 preview 任务 output_target 给出实际目录（与 follow 配置默认不同），A 显式指向该目录。
    $pvWriteCfg('pvt2', $pvFollowRaw());
    $pvTaskResolvedDir = $pvMediaRoot . '/task-resolved-preview';
    @mkdir($pvTaskResolvedDir, 0700, true);
    file_put_contents($pvTaskResolvedDir . '/old.jpg', 'task-row');
    @touch($pvTaskResolvedDir . '/old.jpg', time() - 7200);
    $pv105Store->upsertTask('pvt2:preview', 'pvt2', 'preview', 'on', 'h');
    $pv105Store->updateTask('pvt2:preview', [
        'state' => 'RUNNING', 'output_kind' => 'preview', 'output_target' => $pvTaskResolvedDir, 'preview_retention' => 3600,
    ]);
    $pv105Make('pvta', "#preview.path {$pvTaskResolvedDir}\n");
    $pvTaskShared = \Streaming\Kernel\PreviewPaths::sharedWith(
        'pvta',
        $pvTaskResolvedDir,
        ['pvt2'],
        $pvCfgData,
        $pvIdFor,
        $pvMediaRoot,
        $pv105Cfg,
        $pvFollowSettings,
        $pvTasksFor
    );
    check($pvTaskShared === 'pvt2', '1.0.5 sharedWith detects other channel resolved task preview dir', $pvTaskShared);
    $pvTaskClean = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-task-manual', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvta'],
    ]);
    check(
        ($pvTaskClean['code'] ?? '') === 'preview.dir_shared' && is_file($pvTaskResolvedDir . '/old.jpg'),
        '1.0.5 manual cleanup rejects shared resolved task preview dir',
        json_encode($pvTaskClean, JSON_UNESCAPED_UNICODE)
    );
    // (c) 自动 sweep：B 有任务且目录被 A 的显式 preview.path 引用；配置级探测跳过共享 follow 目录（不删任何图片）。
    $pv105Store->upsertTask('pvf1:preview', 'pvf1', 'preview', 'on', 'h');
    $pv105Store->updateTask('pvf1:preview', [
        'state' => 'RUNNING', 'output_kind' => 'preview', 'output_target' => $pvFollowDiskDir, 'preview_retention' => 3600,
    ]);
    $pvFollowProbe = \Streaming\Kernel\PreviewPaths::sharedDirProbe($pv105Root . '/tvlist', $pvMediaRoot, $pv105Store, $pv105Cfg);
    $pvFollowSweep = (new \Streaming\Infrastructure\CleanupManager($pv105Store, null, null, $pvFollowProbe))->sweepPreviews();
    check(
        ($pvFollowSweep['deleted'] ?? -1) === 0
            && is_file($pvFollowDiskDir . '/old.jpg')
            && is_file($pvTaskResolvedDir . '/old.jpg'),
        '1.0.5 auto preview sweep skips shared follow default dir',
        json_encode($pvFollowSweep)
    );
    // (d) follow 内存默认目录（publish root 在 tmpfs）：预览仍落 <media>/preview/<channel_id>，共享判定识别。
    $pvMemRoot = '/dev/shm/tva-pvmem-' . bin2hex(random_bytes(4));
    $pvPubReg = new \Streaming\Kernel\PublishRegistry($pv105Root . '/config/publish.json');
    $pvPubReg->saveSettings(['defaultPath' => '/', 'root' => $pvMemRoot, 'aliases' => []]);
    $pvWriteCfg('pvm1', $pvFollowRaw());
    $pvMemId = $pvChannelId('pvm1');
    $pvMemPreviewDir = $pvMediaRoot . '/preview/' . $pvMemId;
    @mkdir($pvMemPreviewDir, 0700, true);
    file_put_contents($pvMemPreviewDir . '/old.jpg', 'follow-memory');
    @touch($pvMemPreviewDir . '/old.jpg', time() - 7200);
    $pv105Make('pvma', "#preview.path {$pvMemPreviewDir}\n");
    $pvMemSettings = \Streaming\Kernel\PreviewPaths::publishSettingsFor($pv105Cfg);
    $pvMemShared = \Streaming\Kernel\PreviewPaths::sharedWith(
        'pvma',
        $pvMemPreviewDir,
        ['pvm1'],
        $pvCfgData,
        $pvIdFor,
        $pvMediaRoot,
        $pv105Cfg,
        $pvMemSettings,
        $pvTasksFor
    );
    check($pvMemShared === 'pvm1', '1.0.5 sharedWith detects follow memory default preview dir', $pvMemShared);
    $pvMemClean = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-mem-manual', 'actor' => 'web:admin', 'action' => 'preview.cleanup',
        'payload' => ['channel' => 'pvma'],
    ]);
    check(
        ($pvMemClean['code'] ?? '') === 'preview.dir_shared' && is_file($pvMemPreviewDir . '/old.jpg'),
        '1.0.5 manual cleanup rejects shared follow memory preview dir',
        json_encode($pvMemClean, JSON_UNESCAPED_UNICODE)
    );
    @unlink($pv105Root . '/config/publish.json');

    // 配置 UI：高级配置/编辑页含预览图分组字段与回填；JS 接线与清理按钮。
    $pv105UiRaw = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/ui-pv-hls\n"
        . "#preview.enabled true\n#preview.interval 30s\n#preview.size 640x360\n#preview.format png\n"
        . "#preview.retention 12h\n#preview.path {$tmp}/ui-pv-dir\n";
    $pv105UiHtml = \Streaming\Http\View::editChannel('pvui', ['raw' => $pv105UiRaw, 'digest' => 'd'], $viewCtx);
    check(
        str_contains($pv105UiHtml, 'id="wiz-preview-card"')
            && str_contains($pv105UiHtml, 'id="wiz-preview-enabled"')
            && str_contains($pv105UiHtml, 'id="wiz-preview-interval"')
            && str_contains($pv105UiHtml, 'id="wiz-preview-size"')
            && str_contains($pv105UiHtml, 'id="wiz-preview-format"')
            && str_contains($pv105UiHtml, 'id="wiz-preview-retention"')
            && str_contains($pv105UiHtml, 'id="wiz-preview-path"')
            && str_contains($pv105UiHtml, 'value="30s"')
            && str_contains($pv105UiHtml, 'value="640x360"')
            && str_contains($pv105UiHtml, '<option value="png" selected>png</option>')
            && str_contains($pv105UiHtml, 'value="12h"')
            && str_contains($pv105UiHtml, 'value="' . $tmp . '/ui-pv-dir"')
            && str_contains($pv105UiHtml, '#preview.enabled true'),
        '1.0.5 edit wizard renders preview group with values'
    );
    $pv105NewHtml = \Streaming\Http\View::newChannel($viewCtx + ['advanced' => true]);
    check(
        str_contains($pv105NewHtml, 'id="wiz-preview-card"')
            && str_contains($pv105NewHtml, 'value="60s"')
            && str_contains($pv105NewHtml, 'value="320x180"')
            && str_contains($pv105NewHtml, 'value="6h"')
            && str_contains($pv105NewHtml, '预览图')
            && str_contains($pv105NewHtml, 'id="wiz-preview-enabled"'),
        '1.0.5 new-channel advanced wizard renders preview group'
    );
    $pv105AppJs = (string)@file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($pv105AppJs, 'wiz-preview-enabled')
            && str_contains($pv105AppJs, 'wiz-preview-interval')
            && str_contains($pv105AppJs, 'wiz-preview-retention')
            && str_contains($pv105AppJs, '#preview.enabled ')
            && str_contains($pv105AppJs, 'preview-cleanup')
            && str_contains($pv105AppJs, '/previews/cleanup')
            && str_contains($pv105AppJs, 'deleted_files')
            && str_contains($pv105AppJs, 'data-preview-gallery-wrap')
            && str_contains($pv105AppJs, '未开启预览图生成')
            && str_contains($pv105AppJs, '该频道没有 HLS 输出，无法生成预览图')
            && str_contains($pv105AppJs, '暂无预览图，生成后会显示')
            && str_contains($pv105AppJs, 'formatPlanWarnings')
            && str_contains($pv105AppJs, 'saveWarnings')
            && str_contains($pv105AppJs, '警告：'),
        '1.0.5 app.js wires preview config and cleanup'
    );
    $pv105DetailHtml = \Streaming\Http\View::channelDetail([
        'name' => 'pvdel', 'tab' => 'overview', 'channel' => ['desired_state' => 'off', 'observed_state' => 'STOPPED', 'type' => 'transcode'],
        'events' => [], 'runs' => [], 'sources' => [], 'outputs' => [], 'logs' => [], 'previews' => [], 'playlist' => ['available' => false], 'plan' => null, 'plan_error' => '',
        'tasks' => [], 'health' => [], 'quality' => [], 'sources_extra' => [],
    ], $viewCtx);
    $pv105AdvancedHtml = \Streaming\Http\View::channelDetail([
        'name' => 'pvdel', 'tab' => 'preview', 'channel' => ['desired_state' => 'off', 'observed_state' => 'STOPPED', 'type' => 'transcode'],
        'events' => [], 'runs' => [], 'sources' => [], 'outputs' => [], 'logs' => [], 'previews' => [], 'playlist' => ['available' => false], 'plan' => null, 'plan_error' => '',
        'tasks' => [], 'health' => [], 'quality' => [], 'preview_retention_seconds' => 0,
    ], $viewCtx);
    check(
        str_contains($pv105DetailHtml, 'data-action="preview-cleanup"')
            && str_contains($pv105DetailHtml, 'data-channel="pvdel"')
            && str_contains($pv105DetailHtml, '保留期 6h')
            && str_contains($pv105AdvancedHtml, 'data-action="preview-cleanup"')
            && str_contains($pv105AdvancedHtml, '清理过期预览图')
            && str_contains($pv105AdvancedHtml, '保留期 off'),
        '1.0.5 simple and advanced preview cards have cleanup button'
    );

    // 预览图空态区分：未开启 / 已开启无 HLS / 已开启待生成 / 有图片；简单与高级预览卡都生效。
    $pvEmptyBase = [
        'name' => 'pvempty', 'channel' => ['desired_state' => 'off', 'observed_state' => 'STOPPED', 'type' => 'transcode'],
        'events' => [], 'runs' => [], 'sources' => [], 'outputs' => [], 'logs' => [], 'previews' => [],
        'playlist' => ['available' => false], 'plan' => null, 'plan_error' => '', 'tasks' => [], 'health' => [], 'quality' => [],
    ];
    $pvDisabledSimple = \Streaming\Http\View::channelDetail($pvEmptyBase, $viewCtx);
    $pvDisabledAdvanced = \Streaming\Http\View::channelDetail($pvEmptyBase + ['tab' => 'preview'], $viewCtx);
    $pvNoHlsHtml = \Streaming\Http\View::channelDetail($pvEmptyBase + ['tab' => 'preview', 'preview_enabled' => true, 'preview_has_hls' => false], $viewCtx);
    $pvWaitHtml = \Streaming\Http\View::channelDetail($pvEmptyBase + ['tab' => 'preview', 'preview_enabled' => true, 'preview_has_hls' => true], $viewCtx);
    $pvWaitSimple = \Streaming\Http\View::channelDetail($pvEmptyBase + ['preview_enabled' => true, 'preview_has_hls' => true], $viewCtx);
    $pvWithImages = \Streaming\Http\View::channelDetail(array_merge($pvEmptyBase, [
        'preview_enabled' => true, 'preview_has_hls' => true,
        'previews' => [['name' => 'a.jpg', 'at' => time(), 'size' => 1234, 'url' => '/admin/api/v1/channels/pvempty/preview-image/a.jpg']],
    ]), $viewCtx);
    $pvWithImagesDisabled = \Streaming\Http\View::channelDetail(array_merge($pvEmptyBase, [
        'preview_enabled' => false, 'preview_has_hls' => true,
        'previews' => [['name' => 'a.jpg', 'at' => time(), 'size' => 1234, 'url' => '/admin/api/v1/channels/pvempty/preview-image/a.jpg']],
    ]), $viewCtx);
    check(
        str_contains($pvDisabledSimple, '未开启预览图生成')
            && str_contains($pvDisabledSimple, '高级配置 → 预览图')
            && str_contains($pvDisabledSimple, '/admin/channels/pvempty/edit#wiz-preview-card')
            && str_contains($pvDisabledAdvanced, '未开启预览图生成')
            && str_contains($pvNoHlsHtml, '该频道没有 HLS 输出，无法生成预览图')
            && !str_contains($pvNoHlsHtml, '未开启预览图生成')
            && str_contains($pvWaitHtml, '暂无预览图，生成后会显示')
            && str_contains($pvWaitSimple, '暂无预览图，生成后会显示')
            && !str_contains($pvWaitHtml, '未开启预览图生成')
            && str_contains($pvWithImages, 'data-preview-gallery')
            && str_contains($pvWithImages, 'data-preview-file="a.jpg"')
            && !str_contains($pvWithImages, '未开启预览图生成')
            && str_contains($pvWithImagesDisabled, 'data-preview-gallery')
            && str_contains($pvWithImagesDisabled, 'data-preview-file="a.jpg"')
            && str_contains($pvWithImagesDisabled, '预览图生成未开启（历史图片仍可查看）')
            && !str_contains($pvWithImagesDisabled, '未开启预览图生成'),
        '1.0.5 preview gallery empty states distinguish disabled/no-hls/waiting'
    );

    // 配置保存往返：写入 preview.* 后重新读取一致，非法值被拒绝。
    $pv105SaveRaw = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$pv105Root}/media/pvui-hls\n"
        . "#preview.enabled true\n#preview.interval 45s\n#preview.size 480x270\n#preview.format webp\n#preview.retention 2h\n";
    $pv105Save = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-save', 'actor' => 'web:admin', 'action' => 'config.save',
        'payload' => ['channel' => 'pvuisave', 'raw' => $pv105SaveRaw, 'if_digest' => ''],
    ]);
    $pv105SavedRaw = (string)@file_get_contents($pv105Root . '/tvlist/pvuisave.tvlist');
    $pv105SavedData = (new ConfigLoader())->loadString($pv105SavedRaw, 'pvuisave')->data;
    check(
        ($pv105Save['ok'] ?? false) === true
            && ($pv105SavedData['preview']['enabled'] ?? null) === true
            && ($pv105SavedData['preview']['interval'] ?? '') === '45s'
            && ($pv105SavedData['preview']['size'] ?? '') === '480x270'
            && ($pv105SavedData['preview']['format'] ?? '') === 'webp'
            && ($pv105SavedData['preview']['retention'] ?? '') === '2h',
        '1.0.5 preview config save round-trip',
        json_encode($pv105Save['errors'] ?? $pv105Save['message'] ?? null, JSON_UNESCAPED_UNICODE)
    );
    $pv105BadSave = $pv105Ctrl->handle([
        'request_id' => 'req-pv105-save-bad', 'actor' => 'web:admin', 'action' => 'config.save',
        'payload' => ['channel' => 'pvubad', 'raw' => str_replace('#preview.size 480x270', '#preview.size 480', $pv105SaveRaw), 'if_digest' => ''],
    ]);
    check(
        ($pv105BadSave['ok'] ?? true) === false
            && in_array((string)($pv105BadSave['code'] ?? ''), ['config.invalid', 'config.save.invalid'], true),
        '1.0.5 invalid preview.size rejected',
        (string)($pv105BadSave['code'] ?? '') . ' ' . (string)($pv105BadSave['message'] ?? '')
    );

    $badKey = $setServer->handle([
        'request_id' => 'req-set-2', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['control.listen' => 'x']],
    ]);
    check(($badKey['code'] ?? '') === 'settings.invalid' && ($badKey['status'] ?? 0) === 422, 'stage7 settings whitelist');
    $badRange = $setServer->handle([
        'request_id' => 'req-set-3', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['tick_ms' => 999999]],
    ]);
    check(($badRange['code'] ?? '') === 'settings.invalid', 'stage7 settings range');

    // W36/T4-77：settings.save 接受枚举键 log_ffmpeg_level（含 trace）与布尔键 log_ffmpeg_full，非法值 422。
    $levelSaved = $setServer->handle([
        'request_id' => 'req-set-level-1', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['log_ffmpeg_level' => 'info']],
    ]);
    check(
        ($levelSaved['ok'] ?? false) === true && ($levelSaved['data']['runtime']['log_ffmpeg_level'] ?? '') === 'info',
        'w36 settings save accepts info'
    );
    $levelJson = json_decode((string)file_get_contents($tmp . '/settings-config/runtime.json'), true);
    check(($levelJson['runtime']['log_ffmpeg_level'] ?? '') === 'info', 'w36 runtime.json stores level');
    check((int)($levelJson['runtime']['tick_ms'] ?? 0) === 2000, 'w36 enum save keeps numeric settings');
    $levelTrace = $setServer->handle([
        'request_id' => 'req-set-level-1b', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['log_ffmpeg_level' => 'trace']],
    ]);
    check(
        ($levelTrace['ok'] ?? false) === true && ($levelTrace['data']['runtime']['log_ffmpeg_level'] ?? '') === 'trace',
        't477 settings save accepts trace'
    );
    $levelBad = $setServer->handle([
        'request_id' => 'req-set-level-2', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['log_ffmpeg_level' => 'loud']],
    ]);
    check(($levelBad['code'] ?? '') === 'settings.invalid' && ($levelBad['status'] ?? 0) === 422, 'w36 invalid level 422');
    $levelUpper = $setServer->handle([
        'request_id' => 'req-set-level-3', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['log_ffmpeg_level' => 'INFO']],
    ]);
    check(($levelUpper['data']['runtime']['log_ffmpeg_level'] ?? '') === 'info', 'w36 level normalized lowercase');
    // T4-77：log_ffmpeg_full 必须是 JSON 布尔；非 bool 422，保存后写入 runtime.json。
    $fullSaved = $setServer->handle([
        'request_id' => 'req-set-full-1', 'actor' => 'test', 'action' => 'settings.save',
        'payload' => ['runtime' => ['log_ffmpeg_full' => false]],
    ]);
    check(
        ($fullSaved['ok'] ?? false) === true && ($fullSaved['data']['runtime']['log_ffmpeg_full'] ?? null) === false,
        't477 settings save accepts log_ffmpeg_full false',
        json_encode($fullSaved['data']['runtime'] ?? null)
    );
    $fullJson = json_decode((string)file_get_contents($tmp . '/settings-config/runtime.json'), true);
    check(($fullJson['runtime']['log_ffmpeg_full'] ?? null) === false && ($fullJson['runtime']['log_ffmpeg_level'] ?? '') === 'info', 't477 runtime.json stores log_ffmpeg_full bool');
    foreach (['"false"', '0', 'null'] as $idx => $badFull) {
        $fullBad = $setServer->handle([
            'request_id' => 'req-set-full-bad-' . $idx, 'actor' => 'test', 'action' => 'settings.save',
            'payload' => ['runtime' => ['log_ffmpeg_full' => $badFull === 'null' ? null : json_decode($badFull, true)]],
        ]);
        check(
            ($fullBad['code'] ?? '') === 'settings.invalid' && ($fullBad['status'] ?? 0) === 422,
            't477 non-bool log_ffmpeg_full 422 #' . $idx
        );
    }
    // App::load 读取时非法值回落默认 info / true（与 log_ffmpeg_level 既有回落策略一致）。
    $levelDir = $tmp . '/runtime-levels';
    @mkdir($levelDir, 0700, true);
    file_put_contents($levelDir . '/runtime.json', (string)json_encode(['runtime' => ['log_ffmpeg_level' => 'loud', 'tick_ms' => 1500]]));
    $loadedBad = \Streaming\Kernel\App::mergeRuntimeOverrides(['runtime' => ['log_ffmpeg_level' => 'info']], $levelDir);
    check(
        ($loadedBad['runtime']['log_ffmpeg_level'] ?? '') === 'info' && (int)($loadedBad['runtime']['tick_ms'] ?? 0) === 1500,
        'w36 invalid level falls back on load'
    );
    file_put_contents($levelDir . '/runtime.json', (string)json_encode(['runtime' => ['log_ffmpeg_level' => 'debug']]));
    $loadedGood = \Streaming\Kernel\App::mergeRuntimeOverrides([], $levelDir);
    check(($loadedGood['runtime']['log_ffmpeg_level'] ?? '') === 'debug', 'w36 valid level merged on load');
    file_put_contents($levelDir . '/runtime.json', (string)json_encode(['runtime' => ['log_ffmpeg_level' => 'trace', 'log_ffmpeg_full' => false]]));
    $loadedFull = \Streaming\Kernel\App::mergeRuntimeOverrides([], $levelDir);
    check(
        ($loadedFull['runtime']['log_ffmpeg_level'] ?? '') === 'trace' && ($loadedFull['runtime']['log_ffmpeg_full'] ?? null) === false,
        't477 valid log_ffmpeg_full merged on load'
    );
    file_put_contents($levelDir . '/runtime.json', (string)json_encode(['runtime' => ['log_ffmpeg_level' => 'trace', 'log_ffmpeg_full' => 'yes']]));
    $loadedFullBad = \Streaming\Kernel\App::mergeRuntimeOverrides(['runtime' => ['log_ffmpeg_level' => 'info', 'log_ffmpeg_full' => false]], $levelDir);
    check(
        ($loadedFullBad['runtime']['log_ffmpeg_level'] ?? '') === 'trace' && ($loadedFullBad['runtime']['log_ffmpeg_full'] ?? null) === true,
        't477 invalid log_ffmpeg_full falls back on load'
    );
    // T4-77：守护进程下次计划/对账时读取 runtime.json 刷新日志设置。
    $baseCtx = new \Streaming\Contract\RuntimeContext(root: $root, paths: [], ffmpeg: PHP_BINARY, ffprobe: PHP_BINARY, capabilities: null, logFfmpegLevel: 'info', logFfmpegFull: true);
    file_put_contents($levelDir . '/runtime.json', (string)json_encode(['runtime' => ['log_ffmpeg_level' => 'trace', 'log_ffmpeg_full' => false]]));
    $refreshed = \Streaming\Kernel\App::withRuntimeLogSettings($baseCtx, $levelDir);
    check(
        $refreshed->logFfmpegLevel === 'trace' && $refreshed->logFfmpegFull === false,
        't477 runtime log settings refresh from disk'
    );
    @unlink($levelDir . '/runtime.json');
    $stale = \Streaming\Kernel\App::withRuntimeLogSettings($baseCtx, $levelDir);
    check($stale->logFfmpegLevel === 'info' && $stale->logFfmpegFull === true, 't477 missing runtime.json keeps context');
    $sysHtml = \Streaming\Http\View::system([
        'state' => $store->healthCheck(), 'capabilities' => ['available' => false],
        'listen' => 'tcp://127.0.0.1:18199', 'paths' => ['root' => '/x'],
        'runtime' => ['tick_ms' => 1000, 'log_ffmpeg_level' => 'info'],
    ], $viewCtx);
    check(
        str_contains($sysHtml, 'data-runtime="log_level"') && str_contains($sysHtml, '<option value="info" selected>')
            && str_contains($sysHtml, '<option value="debug">') && str_contains($sysHtml, '转码日志级别'),
        'w36 system page level select'
    );
    $sysHtml = \Streaming\Http\View::system([
        'state' => $store->healthCheck(), 'capabilities' => ['available' => false],
        'listen' => 'tcp://127.0.0.1:18199', 'paths' => ['root' => '/x'], 'runtime' => ['tick_ms' => 1000],
    ], $viewCtx);
    check(str_contains($sysHtml, 'data-action="save-settings"') && str_contains($sysHtml, 'data-runtime="tick_ms"'), 'stage7 settings form rendered');
    check(str_contains($sysHtml, '工具路径') && str_contains($sysHtml, 'data-action="save-tools"'), 't448 tools card rendered');
    $sysHtmlTools = \Streaming\Http\View::system([
        'state' => $store->healthCheck(), 'capabilities' => ['available' => false],
        'listen' => 'tcp://127.0.0.1:18199', 'paths' => ['root' => '/x'], 'runtime' => ['tick_ms' => 1000],
        'tools' => [[
            'key' => 'ffmpeg', 'label' => '转码引擎', 'path' => '/usr/bin/ffmpeg',
            'required' => true, 'available' => true, 'version' => 'ffmpeg version 8.0-test', 'note' => '',
        ]],
        'doctor' => ['ffmpeg' => '/usr/bin/ffmpeg', 'ffprobe' => '/usr/bin/ffprobe', 'socket' => 'unix:///tmp/x.sock',
            'capabilities' => [], 'state' => ['integrity' => 'ok'], 'tools' => []],
        'orphans' => [['pid' => 4242, 'cmd' => '/x/bin/transcoderd --skip-preflight']],
        'gpu' => [
            ['value' => 'nvidia', 'label' => 'NVIDIA', 'state' => 'detected', 'encoders' => 3, 'reason' => '检测到设备与编码器'],
            ['value' => 'cpu', 'label' => 'CPU', 'state' => 'verified', 'encoders' => 10, 'reason' => ''],
        ],
        'api_token' => ['source' => 'file'],
    ], $viewCtx);
    check(str_contains($sysHtmlTools, 'data-tool="ffmpeg"') && str_contains($sysHtmlTools, 'data-tool-state="ffmpeg"'), 't448 tool row rendered');
    check(str_contains($sysHtmlTools, '可用') && str_contains($sysHtmlTools, 'ffmpeg version 8.0-test'), 't448 tool version rendered');
    check(str_contains($sysHtmlTools, 'doctor 结果') && str_contains($sysHtmlTools, 'ffmpeg: /usr/bin/ffmpeg'), 't419 doctor rendered');
    check(str_contains($sysHtmlTools, '孤儿进程（1）') && str_contains($sysHtmlTools, '4242'), 't419 orphan rendered');
    check(str_contains($sysHtmlTools, '/system/diagnostics') && str_contains($sysHtmlTools, '下载诊断包'), 't419 diagnostics download link');
    check(str_contains($sysHtmlTools, 'GPU 检测') && str_contains($sysHtmlTools, 'NVIDIA') && str_contains($sysHtmlTools, '已检测·未验证'), 't449 gpu card rendered');
    check(str_contains($sysHtmlTools, '轮换令牌') && str_contains($sysHtmlTools, '配置文件（后台可轮换）'), 't450b token rotate rendered');
    check(str_contains($sysHtml, '解复用器') && str_contains($sysHtml, 'data-action="refresh-capabilities"'), 't419 capability refresh rendered');

    // t431：列表/详情显示 channel_id；详情给出 /live/<id>/ 与复制按钮。
    $idListHtml = \Streaming\Http\View::channels(['channels' => [[
        'name' => 'demo', 'channel_id' => 'demo', 'type' => 'transcode', 'desired' => 'on', 'observed' => 'RUNNING',
        'enabled' => true, 'digest' => 'd', 'source' => '', 'outputs' => [], 'quality' => null,
    ]]], $viewCtx);
    check(str_contains($idListHtml, '#demo'), 't431 channel list shows id');
    $idDetailHtml = \Streaming\Http\View::channelDetail([
        'name' => 'demo',
        'channel' => ['channel_id' => 'mychid', 'type' => 'transcode', 'desired_state' => 'off', 'observed_state' => 'STOPPED'],
        'tab' => 'overview',
        'tasks' => [],
    ], $viewCtx);
    check(
        str_contains($idDetailHtml, '频道 ID') && str_contains($idDetailHtml, '#mychid')
            && str_contains($idDetailHtml, 'data-copy="mychid"'),
        't431 channel detail shows id and publish url'
    );
    $wizardNewHtml = \Streaming\Http\View::newChannel($viewCtx);
    check(
        str_contains($wizardNewHtml, 'id="new-channel-id"') && str_contains($wizardNewHtml, 'data-action="suggest-channel-id"'),
        't431 wizard has id field and regenerate button'
    );
    $wizardEditHtml = \Streaming\Http\View::editChannel('demo', [
        'exists' => true, 'raw' => "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n",
        'digest' => 'd', 'type' => 'transcode', 'enabled' => false, 'channel_id' => 'mychid',
    ], $viewCtx);
    check(
        str_contains($wizardEditHtml, 'value="mychid" readonly') && !str_contains($wizardEditHtml, 'suggest-channel-id'),
        't431 wizard id readonly on edit'
    );

    // T4-77：运行输出（输出记录设置 / 完整命令 / 完整输出 / 退出原因 / 保留）。
    $t477Paths = [
        'config' => $root . '/config',
        'encoding_params' => $root . '/config/encoding-params',
        'tvlist' => $root . '/config/tvlist',
        'media' => $tmp . '/t477-media',
    ];
    $t477InfoCtx = new \Streaming\Contract\RuntimeContext(
        root: $root, paths: $t477Paths, ffmpeg: PHP_BINARY, ffprobe: PHP_BINARY,
        capabilities: null, logFfmpegLevel: 'info', logFfmpegFull: true,
    );
    $t477TraceCtx = new \Streaming\Contract\RuntimeContext(
        root: $root, paths: $t477Paths, ffmpeg: PHP_BINARY, ffprobe: PHP_BINARY,
        capabilities: null, logFfmpegLevel: 'trace', logFfmpegFull: false,
    );
    $t477Raw = "#type transcode\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/t477-log-out\n";
    $t477CfgInherit = $loader->loadString($t477Raw, 't477log', '');
    $t477CfgOverride = $loader->loadString($t477Raw . "#log.ffmpegLevel trace\n#log.fullOutput false\n", 't477log', '');
    check(
        $t477CfgInherit->digest !== $t477CfgOverride->digest,
        't477 channel log settings change config digest'
    );
    check(
        $t477CfgOverride->get('log.ffmpegLevel') === 'trace' && $t477CfgOverride->get('log.fullOutput') === 'false',
        't477 log settings parsed as strings'
    );
    $t477SpecInherit = $planner->plan($t477CfgInherit, $t477InfoCtx)->processes[0];
    $t477SpecOverride = $planner->plan($t477CfgOverride, $t477InfoCtx)->processes[0];
    $t477At = array_search('-loglevel', $t477SpecInherit->argv, true);
    check(
        $t477At !== false && $t477SpecInherit->argv[$t477At + 1] === 'info'
            && !in_array('-hide_banner', $t477SpecInherit->argv, true)
            && $t477SpecInherit->logLevel === 'info' && $t477SpecInherit->logFull === true,
        't477 inherit uses global info + full output'
    );
    // 2026-12-24：升级后 runtime.json 可能仍是 0.6.x 默认 warning；完整输出开启时至少按 info 记录，
    // 避免 ffmpeg 只写少量告警（旧实测约百字节）导致“下载完整日志”内容过少。
    $t477WarnCtx = new \Streaming\Contract\RuntimeContext(
        root: $root, paths: $t477Paths, ffmpeg: PHP_BINARY, ffprobe: PHP_BINARY,
        capabilities: null, logFfmpegLevel: 'warning', logFfmpegFull: true,
    );
    $t477WarnSpec = $planner->plan($t477CfgInherit, $t477WarnCtx)->processes[0];
    $t477WarnAt = array_search('-loglevel', $t477WarnSpec->argv, true);
    check(
        $t477WarnAt !== false && $t477WarnSpec->argv[$t477WarnAt + 1] === 'info'
            && !in_array('-hide_banner', $t477WarnSpec->argv, true)
            && $t477WarnSpec->logLevel === 'info' && $t477WarnSpec->logFull === true,
        '2026-12-24 full output raises legacy warning to info'
    );
    $t477WarnNoFullCtx = new \Streaming\Contract\RuntimeContext(
        root: $root, paths: $t477Paths, ffmpeg: PHP_BINARY, ffprobe: PHP_BINARY,
        capabilities: null, logFfmpegLevel: 'warning', logFfmpegFull: false,
    );
    $t477WarnNoFullSpec = $planner->plan($t477CfgInherit, $t477WarnNoFullCtx)->processes[0];
    $t477WarnNoFullAt = array_search('-loglevel', $t477WarnNoFullSpec->argv, true);
    check(
        $t477WarnNoFullAt !== false && $t477WarnNoFullSpec->argv[$t477WarnNoFullAt + 1] === 'warning'
            && in_array('-hide_banner', $t477WarnNoFullSpec->argv, true)
            && $t477WarnNoFullSpec->logLevel === 'warning' && $t477WarnNoFullSpec->logFull === false,
        '2026-12-24 full output off keeps explicit warning level'
    );
    $t477CfgWarn = $loader->loadString($t477Raw . "#log.ffmpegLevel warning\n", 't477log', '');
    $t477CfgWarnSpec = $planner->plan($t477CfgWarn, $t477InfoCtx)->processes[0];
    $t477CfgWarnAt = array_search('-loglevel', $t477CfgWarnSpec->argv, true);
    check(
        $t477CfgWarnAt !== false && $t477CfgWarnSpec->argv[$t477CfgWarnAt + 1] === 'info'
            && $t477CfgWarnSpec->logLevel === 'info' && $t477CfgWarnSpec->logFull === true,
        '2026-12-24 channel warning is raised to info while full output is on'
    );
    $t477At2 = array_search('-loglevel', $t477SpecOverride->argv, true);
    check(
        $t477At2 !== false && $t477SpecOverride->argv[$t477At2 + 1] === 'trace'
            && in_array('-hide_banner', $t477SpecOverride->argv, true)
            && !in_array('-nostats', $t477SpecOverride->argv, true)
            && $t477SpecOverride->logLevel === 'trace' && $t477SpecOverride->logFull === false,
        't477 channel override trace + fullOutput false recorded on spec'
    );
    // 频道覆盖 fullOutput=false：保持既有行为（带 -hide_banner），级别继承全局 trace。
    $t477CfgFullFalse = $loader->loadString($t477Raw . "#log.fullOutput false\n", 't477log', '');
    $t477SpecFullFalse = $planner->plan($t477CfgFullFalse, $t477TraceCtx)->processes[0];
    $t477At3 = array_search('-loglevel', $t477SpecFullFalse->argv, true);
    check(
        $t477At3 !== false && $t477SpecFullFalse->argv[$t477At3 + 1] === 'trace'
            && in_array('-hide_banner', $t477SpecFullFalse->argv, true)
            && $t477SpecFullFalse->logFull === false,
        't477 fullOutput false keeps hide_banner and inherits global trace'
    );
    // 频道级 inherit 恢复继承全局。
    $t477CfgInherit2 = $loader->loadString($t477Raw . "#log.ffmpegLevel inherit\n#log.fullOutput inherit\n", 't477log', '');
    $t477SpecInherit2 = $planner->plan($t477CfgInherit2, $t477TraceCtx)->processes[0];
    $t477At4 = array_search('-loglevel', $t477SpecInherit2->argv, true);
    check(
        $t477At4 !== false && $t477SpecInherit2->argv[$t477At4 + 1] === 'trace'
            && in_array('-hide_banner', $t477SpecInherit2->argv, true)
            && $t477SpecInherit2->logFull === false,
        't477 inherit restores global settings'
    );
    // 非法频道值：字段级 422（ConfigException）。
    $t477BadLevel = $loader->loadString($t477Raw . "#log.ffmpegLevel loud\n", 't477log', '');
    $t477BadLevelField = '';
    try {
        $planner->plan($t477BadLevel, $t477InfoCtx);
    } catch (\Streaming\Kernel\ConfigException $e) {
        foreach ($e->errors as $error) {
            if ($error->field === 'log.ffmpegLevel') {
                $t477BadLevelField = $error->field;
            }
        }
    }
    check($t477BadLevelField === 'log.ffmpegLevel', 't477 invalid channel log level rejected');
    $t477BadFull = $loader->loadString($t477Raw . "#log.fullOutput maybe\n", 't477log', '');
    $t477BadFullField = '';
    try {
        $planner->plan($t477BadFull, $t477InfoCtx);
    } catch (\Streaming\Kernel\ConfigException $e) {
        foreach ($e->errors as $error) {
            if ($error->field === 'log.fullOutput') {
                $t477BadFullField = $error->field;
            }
        }
    }
    check($t477BadFullField === 'log.fullOutput', 't477 invalid channel fullOutput rejected');
    // 预览图进程不受影响：固定 error 级、仍带 -hide_banner、logFull=false。
    $t477PreviewRaw = $t477Raw . "#preview.enabled true\n#log.ffmpegLevel trace\n#log.fullOutput true\n";
    $t477PreviewPlan = $planner->plan($loader->loadString($t477PreviewRaw, 't477log', ''), $t477InfoCtx);
    $t477PreviewSpec = null;
    foreach ($t477PreviewPlan->processes as $t477Proc) {
        if ($t477Proc->role === 'preview') {
            $t477PreviewSpec = $t477Proc;
            break;
        }
    }
    $t477PrevAt = $t477PreviewSpec !== null ? array_search('-loglevel', $t477PreviewSpec->argv, true) : false;
    check(
        $t477PreviewSpec !== null && $t477PrevAt !== false
            && $t477PreviewSpec->argv[$t477PrevAt + 1] === 'error'
            && in_array('-hide_banner', $t477PreviewSpec->argv, true)
            && $t477PreviewSpec->logLevel === 'error' && $t477PreviewSpec->logFull === false,
        't477 preview process unaffected by full output settings'
    );

    // T4-77：运行记录持久化（argv / exit_reason / log_level / log_full）与历史运行。
    $t477Store = StateStore::open($tmp . '/t477-runs.sqlite');
    $t477Store->upsertChannel('lo', 'transcode', 'lo-digest', true);
    $t477Store->setDesiredState('lo', 'on');
    $t477Store->upsertTask('lo:main', 'lo', 'main', 'on', 'lo-hash');
    $t477Argv = ['/usr/bin/ffmpeg', '-loglevel', 'trace', '-i', 'rtsp://user:pass@10.0.0.5/live', '-f', 'hls'];
    $t477RunId = $t477Store->startRun('lo:main', 1, 7001, 7001, 1, 'boot', 'digest', $tmp . '/t477-run.log', $t477Argv, 'trace', true);
    $t477Row = $t477Store->getRunForChannel('lo', $t477RunId);
    $t477StoredArgv = json_decode((string)($t477Row['argv'] ?? ''), true);
    check(
        is_array($t477StoredArgv) && $t477StoredArgv === $t477Argv
            && ($t477Row['log_level'] ?? '') === 'trace' && (int)($t477Row['log_full'] ?? -1) === 1,
        't477 startRun persists argv, log level and full flag'
    );
    $t477Store->finishRun($t477RunId, 'EXITED', 1, null);
    $t477ReasonCode = $t477Store->getRunForChannel('lo', $t477RunId);
    check(($t477ReasonCode['exit_reason'] ?? '') === 'exit_code', 't477 exit_reason exit_code');
    $t477RunSig = $t477Store->startRun('lo:main', 2, 7002, 7002, 1, 'boot', 'digest', $tmp . '/t477-run2.log');
    $t477Store->finishRun($t477RunSig, 'EXITED', null, 9);
    check(($t477Store->getRunForChannel('lo', $t477RunSig)['exit_reason'] ?? '') === 'signal', 't477 exit_reason signal');
    $t477RunOk = $t477Store->startRun('lo:main', 3, 7003, 7003, 1, 'boot', 'digest', $tmp . '/t477-run3.log');
    $t477Store->finishRun($t477RunOk, 'EXITED', 0, null);
    check(($t477Store->getRunForChannel('lo', $t477RunOk)['exit_reason'] ?? '') === 'completed', 't477 exit_reason completed');
    $t477RunStop = $t477Store->startRun('lo:main', 4, 7004, 7004, 1, 'boot', 'digest', $tmp . '/t477-run4.log');
    $t477Store->finishRun($t477RunStop, 'STOPPED', null, 15);
    check(($t477Store->getRunForChannel('lo', $t477RunStop)['exit_reason'] ?? '') === 'planned_stop', 't477 exit_reason planned_stop');
    // 历史运行（升级前无 argv 列值）：argv 为空，不能拿当前计划冒充。
    $t477Store->pdo()->exec("INSERT INTO task_runs (id, task_id, attempt, state, started_at, log_path) VALUES ('run_old_history', 'lo:main', 9, 'EXITED', 1000, NULL)");
    $t477OldRow = $t477Store->getRunForChannel('lo', 'run_old_history');
    check(
        $t477OldRow !== null && array_key_exists('argv', $t477OldRow) && $t477OldRow['argv'] === null
            && array_key_exists('log_level', $t477OldRow) && $t477OldRow['log_level'] === null
            && array_key_exists('log_full', $t477OldRow) && $t477OldRow['log_full'] === null,
        't477 history run has no argv recorded',
        json_encode($t477OldRow)
    );
    // 最近已完成/最近异常运行选择（按 ended_at 排序；排除辅助批处理角色）。
    $t477Store->pdo()->exec("UPDATE task_runs SET ended_at = 1000 WHERE id = 'run_old_history'");
    $t477Store->pdo()->exec("UPDATE task_runs SET ended_at = 2000 WHERE id = '{$t477RunId}'");
    $t477Store->pdo()->exec("UPDATE task_runs SET ended_at = 2001 WHERE id = '{$t477RunSig}'");
    $t477Store->pdo()->exec("UPDATE task_runs SET ended_at = 2002 WHERE id = '{$t477RunOk}'");
    $t477Store->pdo()->exec("UPDATE task_runs SET ended_at = 2003 WHERE id = '{$t477RunStop}'");
    $t477LatestFinished = $t477Store->latestFinishedRunForChannel('lo');
    $t477LatestAbnormal = $t477Store->latestAbnormalRunForChannel('lo');
    check(
        ($t477LatestFinished['id'] ?? '') === $t477RunStop,
        't477 latest finished run picks STOPPED run'
    );
    check(
        ($t477LatestAbnormal['id'] ?? '') === $t477RunSig,
        't477 latest abnormal run picks signal run'
    );

    // T4-77：ProcessBackend 写 `<日志文件>.cmd`（脱敏、0600）且实例日志保留原始全量 stdout/stderr。
    // 注意：WSL 的 /opt/frampp/bin/php 是包装脚本，PHP_BINARY 指向测试脚本本身，不能拿来当子进程可执行文件。
    if (DIRECTORY_SEPARATOR === '/') {
        $t477Pb = new ProcessBackend($tmp . '/t477-pb-logs', $tmp . '/t477-pb-media');
        $t477PbSpec = new ProcessSpec(
            role: 'main',
            binary: '/bin/sh',
            argv: [
                '/bin/sh',
                '-c',
                'printf "out-line\n"; printf "token=abc123\n"; printf "err-line rtsp://user:pass@10.0.0.1/live\n" >&2',
                'rtsp://user:pass@10.0.0.1/live',
            ],
            logLevel: 'trace',
            logFull: true,
        );
        $t477Handle = $t477Pb->spawn($t477PbSpec, 'pbch');
        $t477PbLog = (string)$t477Handle->logPath;
        $t477PbCmd = $t477PbLog . '.cmd';
        $t477Deadline = microtime(true) + 3;
        $t477PbLogText = '';
        while (microtime(true) < $t477Deadline) {
            $t477PbLogText = (string)@file_get_contents($t477PbLog);
            if (str_contains($t477PbLogText, 'err-line')) {
                break;
            }
            usleep(50000);
        }
        $t477Handle->close();
        $t477PbLogText = (string)@file_get_contents($t477PbLog);
        $t477PbCmdText = (string)@file_get_contents($t477PbCmd);
        check(
            is_file($t477PbLog) && str_contains($t477PbLogText, 'out-line') && str_contains($t477PbLogText, 'err-line')
                && str_contains($t477PbLogText, 'user:pass') && str_contains($t477PbLogText, 'token=abc123'),
            't477 instance log keeps raw full stdout and stderr',
            substr($t477PbLogText, 0, 200)
        );
        check(
            is_file($t477PbCmd) && str_contains($t477PbCmdText, 'rtsp://***:***@10.0.0.1/live')
                && str_contains($t477PbCmdText, 'token=***')
                && !str_contains($t477PbCmdText, 'user:pass') && !str_contains($t477PbCmdText, 'abc123')
                && str_contains($t477PbCmdText, '/bin/sh'),
            't477 cmd file written sanitized next to log',
            substr($t477PbCmdText, 0, 300)
        );
        check((fileperms($t477PbCmd) & 0777) === 0600, 't477 cmd file mode 0600');
    } else {
        check(true, 't477 instance log keeps raw full stdout and stderr (linux only)');
        check(true, 't477 cmd file written sanitized next to log (linux only)');
        check(true, 't477 cmd file mode 0600 (linux only)');
    }

    // T4-77：kill -9 后先判活再取退出状态，信号不能丢（proc_get_status 仅首次返回 termsig）。
    if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_kill')) {
        $t477KillPb = new ProcessBackend($tmp . '/t477-kill-logs', $tmp . '/t477-kill-media');
        $t477KillSpec = new ProcessSpec(
            role: 'main',
            binary: '/bin/sleep',
            argv: ['/bin/sleep', '30'],
            logLevel: 'info',
            logFull: true,
        );
        $t477KillHandle = $t477KillPb->spawn($t477KillSpec, 'killch');
        posix_kill($t477KillHandle->pid, 9);
        $t477KillDeadline = microtime(true) + 3;
        while (microtime(true) < $t477KillDeadline && $t477KillHandle->isAlive()) {
            usleep(50000);
        }
        $t477KillExit = $t477KillHandle->exitStatus();
        $t477KillHandle->close();
        check(
            ($t477KillExit['exit_signal'] ?? null) === 9
                && array_key_exists('exit_code', $t477KillExit) && $t477KillExit['exit_code'] === null,
            't477 kill -9 exit signal captured after liveness check',
            json_encode($t477KillExit)
        );
    } else {
        check(true, 't477 kill -9 exit signal captured after liveness check (linux only)');
    }

    // T4-77：日志保留保护——运行中不删、最新完成/最近异常优先保留、.cmd 随日志删除、容量过小给提示。
    $t477CleanRoot = $tmp . '/t477-clean-logs';
    $t477CleanDir = $t477CleanRoot . '/instances/cl';
    @mkdir($t477CleanDir, 0700, true);
    $t477CleanStore = StateStore::open($tmp . '/t477-clean.sqlite');
    $t477CleanStore->upsertChannel('cl', 'transcode', 'cl-digest', true);
    $t477CleanStore->upsertTask('cl:main', 'cl', 'main', 'on', 'cl-hash');
    $t477CleanStore->upsertTask('cl:aux', 'cl', 'main', 'on', 'cl-hash2');
    $t477MkLog = static function (string $name) use ($t477CleanDir): string {
        $path = $t477CleanDir . '/' . $name;
        file_put_contents($path, str_repeat('x', 100));
        file_put_contents($path . '.cmd', "cmd\n");
        return $path;
    };
    $t477LogRun = $t477MkLog('run.log');      // 运行中（最老，绝不删）
    $t477LogC = $t477MkLog('older.log');      // 较旧已完成（可删）
    $t477LogB = $t477MkLog('abnormal.log');   // 最近异常（保护）
    $t477LogA = $t477MkLog('latest.log');     // 最新完成（保护）
    $t477R1 = $t477CleanStore->startRun('cl:main', 1, 1, 1, 0, 'b', 'd', $t477LogC);
    $t477CleanStore->finishRun($t477R1, 'EXITED', 0, null);
    $t477R2 = $t477CleanStore->startRun('cl:main', 2, 2, 2, 0, 'b', 'd', $t477LogB);
    $t477CleanStore->finishRun($t477R2, 'EXITED', 1, null);
    $t477R3 = $t477CleanStore->startRun('cl:main', 3, 3, 3, 0, 'b', 'd', $t477LogA);
    $t477CleanStore->finishRun($t477R3, 'EXITED', 0, null);
    $t477RRun = $t477CleanStore->startRun('cl:aux', 1, 4, 4, 0, 'b', 'd', $t477LogRun);
    $t477CleanStore->pdo()->exec("UPDATE task_runs SET ended_at = 100 WHERE id = '{$t477R1}'");
    $t477CleanStore->pdo()->exec("UPDATE task_runs SET ended_at = 200 WHERE id = '{$t477R2}'");
    $t477CleanStore->pdo()->exec("UPDATE task_runs SET ended_at = 300 WHERE id = '{$t477R3}'");
    @touch($t477LogRun, time() - 10 * 86400);
    @touch($t477LogRun . '.cmd', time() - 10 * 86400);
    @touch($t477LogC, time() - 400);
    @touch($t477LogC . '.cmd', time() - 400);
    @touch($t477LogB, time() - 300);
    @touch($t477LogB . '.cmd', time() - 300);
    @touch($t477LogA, time() - 200);
    @touch($t477LogA . '.cmd', time() - 200);
    $t477Cleaner = new \Streaming\Infrastructure\LogCleaner();
    $t477Cleaned = $t477Cleaner->cleanup($t477CleanRoot, 7, 150, $t477CleanStore);
    check(
        is_file($t477LogRun) && is_file($t477LogRun . '.cmd'),
        't477 running log never deleted even when old'
    );
    check(
        !is_file($t477LogC) && !is_file($t477LogC . '.cmd'),
        't477 oldest unprotected log and cmd deleted under quota'
    );
    check(
        is_file($t477LogA) && is_file($t477LogA . '.cmd') && is_file($t477LogB) && is_file($t477LogB . '.cmd'),
        't477 latest completed and latest abnormal logs kept'
    );
    check(
        ($t477Cleaned['overQuota'] ?? false) === true && str_contains((string)($t477Cleaned['hint'] ?? ''), 'log_max_bytes_per_channel'),
        't477 over-quota hint returned when protected logs exceed cap'
    );
    // 超过保留天数的非运行日志仍按天数清理。
    $t477OldLog = $t477CleanDir . '/old-age.log';
    file_put_contents($t477OldLog, 'old');
    file_put_contents($t477OldLog . '.cmd', 'oldcmd');
    @touch($t477OldLog, time() - 10 * 86400);
    @touch($t477OldLog . '.cmd', time() - 10 * 86400);
    $t477Cleaned2 = $t477Cleaner->cleanup($t477CleanRoot, 7, 524288000, $t477CleanStore);
    check(!is_file($t477OldLog) && !is_file($t477OldLog . '.cmd'), 't477 expired log and cmd deleted by keep days');

    // T4-78：运行输出界面（运行输出 tab / 完整命令 / 完整输出 / 输出记录设置 / 退出摘要 / 快捷入口 / 系统页设置）。
    $t478Now = time();
    $t478RunId = 'run_abc123def4567890';
    $t478Run = [
        'id' => $t478RunId, 'task_id' => 'demo:main', 'attempt' => 2, 'state' => 'RUNNING',
        'pid' => 4321, 'pgid' => 4321, 'started_at' => $t478Now - 120, 'ended_at' => null,
        'exit_code' => null, 'exit_signal' => null, 'exit_reason' => 'unknown',
        'log_level' => 'trace', 'log_full' => true, 'has_argv' => true, 'argv_recorded' => true,
        'argv' => ['/usr/bin/ffmpeg', '-loglevel', 'trace', '-i', 'rtsp://***:***@host/x', 'token=***'],
        'command' => "'/usr/bin/ffmpeg' '-loglevel' 'trace' '-i' 'rtsp://***:***@host/x' 'token=***'",
        'role' => 'main', 'channel' => 'demo',
        'log_path' => '/var/log/instances/demo/main.20261220.log',
        'cmd_path' => '/var/log/instances/demo/main.20261220.log.cmd', 'cmd_available' => true,
        'log_available' => true, 'log_bytes' => 2048, 'log_lines' => 12,
        'log_updated_at' => $t478Now, 'log_running' => true,
    ];
    $t478SummaryRun = [
        'id' => $t478RunId, 'task_id' => 'demo:main', 'attempt' => 2, 'state' => 'RUNNING',
        'pid' => 4321, 'pgid' => 4321, 'started_at' => $t478Now - 120, 'ended_at' => null,
        'exit_code' => null, 'exit_signal' => null, 'exit_reason' => 'unknown',
        'log_level' => 'trace', 'log_full' => true, 'has_argv' => true, 'argv_recorded' => true,
        'log_available' => true, 'log_bytes' => 2048, 'log_running' => true, 'log_updated_at' => $t478Now,
    ];
    $t478KillSummary = [
        'id' => 'run_kill_0001', 'task_id' => 'demo:main', 'attempt' => 3, 'state' => 'EXITED',
        'pid' => null, 'pgid' => null, 'started_at' => $t478Now - 300, 'ended_at' => $t478Now - 60,
        'exit_code' => null, 'exit_signal' => 9, 'exit_reason' => 'signal',
        'log_level' => 'warning', 'log_full' => false, 'has_argv' => true, 'argv_recorded' => true,
        'log_available' => false, 'log_bytes' => 0, 'log_running' => false, 'log_updated_at' => null,
    ];
    $t478ExitSummary = ['channel' => 'demo', 'abnormal' => true, 'summary' => [
        'run_id' => 'run_kill_0001', 'task_id' => 'demo:main', 'role' => 'main',
        'started_at' => $t478Now - 300, 'ended_at' => $t478Now - 60,
        'exit_code' => null, 'exit_signal' => 9, 'exit_reason' => 'signal',
        'reason_text' => '进程被信号 9（SIGKILL）终止', 'reason_detail' => '',
        'task_state' => 'BACKOFF', 'attempts' => 3, 'next_attempt_at' => $t478Now + 5, 'quarantined' => false,
        'argv_recorded' => true, 'log_available' => true, 'log_level' => 'warning', 'log_full' => false,
        'events' => [
            ['id' => 11, 'kind' => 'task.exited', 'reason' => '', 'detail' => '{"exit_code":null,"exit_signal":9}', 'at' => $t478Now - 60],
            ['id' => 10, 'kind' => 'task.backoff', 'reason' => 'exit', 'detail' => 'attempts=3 delay=5s', 'at' => $t478Now - 60],
        ],
        'incident' => ['id' => 7, 'reason' => 'task.exited', 'created_at' => $t478Now - 60, 'exit_code' => null, 'exit_signal' => 9,
            'log_bytes' => 2048, 'snapshot_bytes' => 2000, 'head' => 'first-line', 'tail' => 'last-line'],
    ]];
    $t478Base = [
        'name' => 'demo', 'tab' => 'outputruns',
        'channel' => ['channel_id' => 'demo1', 'type' => 'transcode', 'desired_state' => 'on', 'observed_state' => 'BACKOFF'],
        'config' => ['exists' => true, 'raw' => "#type transcode\n", 'digest' => 'd', 'inputs' => [], 'outputs' => []],
        'description' => '', 'tasks' => [], 'events' => [], 'runs' => [$t478SummaryRun, $t478KillSummary],
        'sources' => [], 'outputs' => [], 'logs' => [], 'previews' => [],
        'playlist' => ['available' => false], 'plan' => null, 'plan_error' => '',
        'service_summary' => ['slices' => ['available' => false], 'cache' => null, 'update' => ['state' => 'stopped']],
        'update_history' => [],
        'exit_summary' => $t478ExitSummary,
    ];
    $t478OutputData = $t478Base + [
        'run_output' => [
            'runs' => [$t478SummaryRun, $t478KillSummary],
            'selected_run_id' => $t478RunId,
            'run' => $t478Run,
            'settings' => ['channel_level' => 'trace', 'channel_full' => 'false', 'global_level' => 'info', 'global_full' => true],
            'retention' => ['keep_days' => 7, 'max_bytes_per_channel' => 524288000, 'used_bytes' => 2048, 'over_quota' => false, 'hint' => ''],
        ],
    ];
    $t478Html = \Streaming\Http\View::channelDetail($t478OutputData, $viewCtx);
    check(
        str_contains($t478Html, '?tab=outputruns') && str_contains($t478Html, '运行输出')
            && str_contains($t478Html, 'tab=outputruns&reason=1#exit-summary') && str_contains($t478Html, '查看退出原因'),
        't478 outputruns tab and abnormal header link'
    );
    check(
        str_contains($t478Html, '异常退出摘要') && str_contains($t478Html, '查看原因')
            && str_contains($t478Html, '进程被信号 9（SIGKILL）终止') && str_contains($t478Html, 'data-action="retry"')
            && str_contains($t478Html, '最近相关事件') && str_contains($t478Html, '查看日志首尾快照')
            && str_contains($t478Html, '下载快照日志') && str_contains($t478Html, '查看本次指令')
            && str_contains($t478Html, '查看完整输出'),
        't478 exit summary and reason panel'
    );
    check(
        str_contains($t478Html, '本次运行的完整指令') && str_contains($t478Html, 'id="run-output-command"')
            && str_contains($t478Html, '-loglevel') && str_contains($t478Html, 'rtsp://***:***@host/x')
            && str_contains($t478Html, 'token=***') && !str_contains($t478Html, 'user:pass')
            && str_contains($t478Html, '凭据已隐藏') && str_contains($t478Html, 'data-action="copy-text"')
            && str_contains($t478Html, '/var/log/instances/demo/main.20261220.log.cmd')
            && str_contains($t478Html, '复制路径'),
        't478 command sanitized and copyable'
    );
    check(
        str_contains($t478Html, 'id="run-output-log-card"') && str_contains($t478Html, 'data-action="run-output-log-head"')
            && str_contains($t478Html, 'data-action="run-output-log-more"') && str_contains($t478Html, 'data-action="run-output-log-tail"')
            && str_contains($t478Html, 'data-action="run-output-log-refresh"')
            && str_contains($t478Html, 'href="/api/v1/channels/demo/runs/' . $t478RunId . '/log?download=1"')
            && str_contains($t478Html, 'id="run-output-log"')
            && str_contains($t478Html, '/var/log/instances/demo/main.20261220.log')
            && str_contains($t478Html, '完整记录（原始全量）')
            && str_contains($t478Html, '复制日志路径') && str_contains($t478Html, '复制命令文本路径'),
        't478 full output viewer and server paths'
    );
    check(
        str_contains($t478Html, '输出记录设置') && str_contains($t478Html, 'data-action="run-output-save"')
            && str_contains($t478Html, 'data-action="run-output-max"') && str_contains($t478Html, '最大程度记录')
            && str_contains($t478Html, '<option value="trace" selected>') && str_contains($t478Html, '<option value="false" selected>')
            && str_contains($t478Html, '继承全局') && str_contains($t478Html, '下次运行生效')
            && str_contains($t478Html, '当前日志级别为“信息”') && str_contains($t478Html, '保存完整输出为“开”'),
        't478 output record settings form'
    );
    check(
        str_contains($t478Html, $t478RunId) && str_contains($t478Html, 'run_kill_0001')
            && str_contains($t478Html, '当前查看') && str_contains($t478Html, '跟踪（最高程度） · 完整')
            && str_contains($t478Html, '警告 · 普通'),
        't478 run list default selection and history switching'
    );
    $t478OldRun = [
        'id' => 'run_old_0001', 'task_id' => 'demo:main', 'attempt' => 1, 'state' => 'STOPPED',
        'started_at' => $t478Now - 1000, 'ended_at' => $t478Now - 900,
        'exit_code' => null, 'exit_signal' => 15, 'exit_reason' => 'planned_stop',
        'log_level' => 'info', 'log_full' => null, 'has_argv' => false, 'argv_recorded' => false,
        'argv' => null, 'command' => null, 'role' => 'main', 'channel' => 'demo',
        'log_path' => null, 'cmd_path' => null, 'cmd_available' => false,
        'log_available' => false, 'log_bytes' => 0, 'log_lines' => null, 'log_updated_at' => null, 'log_running' => false,
    ];
    $t478OldSummary = [
        'id' => 'run_old_0001', 'task_id' => 'demo:main', 'attempt' => 1, 'state' => 'STOPPED',
        'started_at' => $t478Now - 1000, 'ended_at' => $t478Now - 900,
        'exit_code' => null, 'exit_signal' => 15, 'exit_reason' => 'planned_stop',
        'log_level' => 'info', 'log_full' => null, 'has_argv' => false, 'argv_recorded' => false,
        'log_available' => false, 'log_bytes' => 0, 'log_running' => false, 'log_updated_at' => null,
    ];
    $t478OldData = $t478Base;
    $t478OldData['channel']['observed_state'] = 'RUNNING';
    $t478OldData['exit_summary'] = ['channel' => 'demo', 'abnormal' => false, 'summary' => null];
    $t478OldData['run_output'] = [
        'runs' => [$t478OldSummary],
        'selected_run_id' => 'run_old_0001',
        'run' => $t478OldRun,
        'settings' => ['channel_level' => 'inherit', 'channel_full' => 'inherit', 'global_level' => 'info', 'global_full' => true],
    ];
    $t478OldHtml = \Streaming\Http\View::channelDetail($t478OldData, $viewCtx);
    check(
        str_contains($t478OldHtml, '该次运行未记录完整指令')
            && str_contains($t478OldHtml, '查看当前计划指令')
            && str_contains($t478OldHtml, 'tab=transcode#plan-diag')
            && str_contains($t478OldHtml, '当前计划指令为下一步启动使用，不是该次运行的指令')
            && str_contains($t478OldHtml, '该次运行未记录是否开启完整输出。')
            && str_contains($t478OldHtml, '日志文件不可用')
            && !str_contains($t478OldHtml, 'id="run-output-command"')
            && !str_contains($t478OldHtml, '异常退出摘要')
            && !str_contains($t478OldHtml, '查看退出原因'),
        't478 history run has no fake command and normal stop has no exit summary'
    );
    $t478FalseRun = array_merge($t478Run, ['id' => 'run_false_0001', 'log_full' => false, 'log_level' => 'warning']);
    $t478FalseSummary = array_merge($t478SummaryRun, ['id' => 'run_false_0001', 'log_full' => false, 'log_level' => 'warning']);
    $t478FalseData = $t478OutputData;
    $t478FalseData['run_output']['runs'] = [$t478FalseSummary];
    $t478FalseData['run_output']['selected_run_id'] = 'run_false_0001';
    $t478FalseData['run_output']['run'] = $t478FalseRun;
    $t478FalseHtml = \Streaming\Http\View::channelDetail($t478FalseData, $viewCtx);
    check(
        str_contains($t478FalseHtml, '本次未开启完整记录：普通实例日志允许裁剪，不保证完整。')
            && str_contains($t478FalseHtml, '普通记录（不保证完整）')
            && str_contains($t478FalseHtml, 'data-log-full="0"'),
        't478 not-full run marker'
    );
    $t478LogsData = $t478OldData;
    $t478LogsData['tab'] = 'logs';
    $t478LogsData['logs'] = [['file' => 'main.20261220.log', 'lines' => ['line-a'], 'updated_at' => $t478Now]];
    $t478LogsData['run_log_map'] = ['main.20261220.log' => 'run_kill_0001'];
    $t478LogsData['exit_summary'] = $t478ExitSummary;
    unset($t478LogsData['run_output']);
    $t478LogsHtml = \Streaming\Http\View::channelDetail($t478LogsData, $viewCtx);
    check(
        str_contains($t478LogsHtml, '完整输出')
            && str_contains($t478LogsHtml, '/channels/demo?tab=outputruns&amp;run_id=run_kill_0001#run-output-log')
            && str_contains($t478LogsHtml, '异常退出摘要') && str_contains($t478LogsHtml, '查看原因')
            && !str_contains($t478LogsHtml, '/var/log/instances'),
        't478 logs tab exit summary and full output shortcut'
    );
    $t478RunsData = $t478OldData;
    $t478RunsData['tab'] = 'runs';
    $t478RunsData['runs'] = [$t478SummaryRun, $t478KillSummary, $t478OldSummary];
    unset($t478RunsData['run_output']);
    $t478RunsHtml = \Streaming\Http\View::channelDetail($t478RunsData, $viewCtx);
    check(
        str_contains($t478RunsHtml, '指令')
            && str_contains($t478RunsHtml, '/channels/demo?tab=outputruns&amp;run_id=' . $t478RunId)
            && str_contains($t478RunsHtml, '/channels/demo?tab=outputruns&amp;run_id=run_kill_0001&amp;reason=1#exit-summary'),
        't478 runs tab command and exit links'
    );
    $t478EventsData = $t478OldData;
    $t478EventsData['tab'] = 'events';
    $t478EventsData['events'] = [
        ['kind' => 'task.exited', 'at' => $t478Now, 'channel' => 'demo', 'detail' => '', 'reason' => ''],
        ['kind' => 'config.saved', 'at' => $t478Now - 1, 'channel' => 'demo', 'detail' => '', 'reason' => ''],
    ];
    unset($t478EventsData['run_output']);
    $t478EventsHtml = \Streaming\Http\View::channelDetail($t478EventsData, $viewCtx);
    check(
        substr_count($t478EventsHtml, '查看退出原因') === 1
            && str_contains($t478EventsHtml, 'tab=outputruns&amp;reason=1#exit-summary'),
        't478 events abnormal row jumps to exit reason'
    );
    $t478TransData = $t478OldData;
    $t478TransData['tab'] = 'transcode';
    $t478TransData['plan'] = ['kind' => 'service', 'digest' => 'x', 'processes' => [
        ['role' => 'main', 'argv' => ['ffmpeg', '-i', 'x'], 'labels' => []],
    ], 'warnings' => [], 'meta' => ['merge_units' => [['profile' => 'h264-360', 'outputs' => 1]]]];
    unset($t478TransData['run_output']);
    $t478TransHtml = \Streaming\Http\View::channelDetail($t478TransData, $viewCtx);
    check(
        str_contains($t478TransHtml, '当前计划指令') && str_contains($t478TransHtml, '下一步启动使用，不是已运行的指令')
            && str_contains($t478TransHtml, 'id="plan-diag"') && str_contains($t478TransHtml, '转码单元'),
        't478 transcode current plan instruction label'
    );
    $t478OverviewData = $t478OutputData;
    $t478OverviewData['tab'] = 'overview';
    $t478OverviewHtml = \Streaming\Http\View::channelDetail($t478OverviewData, $viewCtx);
    check(
        str_contains($t478OverviewHtml, '查看退出原因') && str_contains($t478OverviewHtml, '?tab=outputruns')
            && !str_contains($t478OverviewHtml, '本次运行的完整指令')
            && !str_contains($t478OverviewHtml, '/var/log/instances')
            && !str_contains($t478OverviewHtml, 'run-output-command'),
        't478 overview keeps exit link and hides command and log path'
    );
    $t478NormalData = $t478OutputData;
    $t478NormalData['tab'] = 'overview';
    $t478NormalData['channel']['observed_state'] = 'RUNNING';
    $t478NormalHtml = \Streaming\Http\View::channelDetail($t478NormalData, $viewCtx);
    check(!str_contains($t478NormalHtml, '查看退出原因'), 't478 normal state has no exit reason link');
    $t478OpenData = $t478OutputData;
    $t478OpenData['reason_open'] = true;
    check(
        str_contains(\Streaming\Http\View::channelDetail($t478OpenData, $viewCtx), 'id="exit-summary" open>'),
        't478 reason panel opens with reason flag'
    );
    // 系统页运行设置：trace 选项、默认 info、保存完整输出开关（默认开）、旧文案清理。
    $t478SysHtml = \Streaming\Http\View::system([
        'state' => $store->healthCheck(), 'capabilities' => ['available' => false],
        'listen' => 'tcp://127.0.0.1:18199', 'paths' => ['root' => '/x'],
        'runtime' => ['tick_ms' => 1000, 'log_ffmpeg_level' => 'info', 'log_ffmpeg_full' => true],
    ], $viewCtx);
    check(
        str_contains($t478SysHtml, '<option value="trace">跟踪（trace，最高程度）</option>')
            && str_contains($t478SysHtml, '<option value="info" selected>')
            && str_contains($t478SysHtml, 'data-runtime="log_full"')
            && str_contains($t478SysHtml, 'data-runtime-type="bool"')
            && str_contains($t478SysHtml, '<option value="true" selected>')
            && str_contains($t478SysHtml, '保存完整输出')
            && str_contains($t478SysHtml, '默认“信息”')
            && !str_contains($t478SysHtml, '默认 warning')
            && !str_contains($t478SysHtml, 'warning（警告，默认）')
            && !str_contains($t478SysHtml, 'ffmpeg'),
        't478 system page trace option and full output switch'
    );
    $t478SysTraceHtml = \Streaming\Http\View::system([
        'state' => $store->healthCheck(), 'capabilities' => ['available' => false],
        'listen' => 'tcp://127.0.0.1:18199', 'paths' => ['root' => '/x'],
        'runtime' => ['tick_ms' => 1000, 'log_ffmpeg_level' => 'trace', 'log_ffmpeg_full' => false],
    ], $viewCtx);
    check(
        str_contains($t478SysTraceHtml, '<option value="trace" selected>')
            && str_contains($t478SysTraceHtml, '<option value="false" selected>')
            && str_contains($t478SysTraceHtml, '日志级别决定记录多少'),
        't478 system page reflects trace and full=false'
    );
    $t478Js = (string)file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($t478Js, 'RUNTIME_KEY_ALIASES = { log_level: "log_ffmpeg_level", log_full: "log_ffmpeg_full" }')
            && str_contains($t478Js, 'runtimeType === "bool"')
            && str_contains($t478Js, '"run-output-save"')
            && str_contains($t478Js, '"run-output-max"')
            && str_contains($t478Js, '"run-output-log-refresh"')
            && str_contains($t478Js, '保存完整输出=开、日志级别=跟踪（最高程度）')
            && str_contains($t478Js, '滚动重启')
            && str_contains($t478Js, '磁盘')
            && str_contains($t478Js, 'saveRunOutputSettings("trace", "true")')
            && str_contains($t478Js, '/log?offset=')
            && str_contains($t478Js, '#log\\.(ffmpegLevel|fullOutput)'),
        't478 app.js settings, max confirm and chunk viewer wiring'
    );

    // T4-79 D1：带凭据的输入源 URL 在所有只读展示位置统一脱敏，保留 URL/参数结构；无凭据 URL 原样显示。
    $d1CredSource = 'rtsp://alice:s3cret@127.0.0.1:9554/live?token=abc123&password=pw9';
    $d1MaskedSource = 'rtsp://***:***@127.0.0.1:9554/live?token=***&password=***';
    $d1MaskedHtml = 'rtsp://***:***@127.0.0.1:9554/live?token=***&amp;password=***';
    check(
        \Streaming\Kernel\RunOutput::sanitizeText($d1CredSource) === $d1MaskedSource
            && \Streaming\Kernel\RunOutput::sanitizeText('rtsp://127.0.0.1:554/live/plain') === 'rtsp://127.0.0.1:554/live/plain',
        'd1 sanitize helper reuses shared rules and keeps URL structure'
    );
    $d1ListHtml = \Streaming\Http\View::channels(['channels' => [[
        'name' => 'credch', 'channel_id' => 'cred', 'type' => 'transcode', 'desired' => 'on', 'observed' => 'STOPPED',
        'enabled' => true, 'digest' => 'd', 'source' => $d1CredSource, 'outputs' => [], 'quality' => null,
    ]]], $viewCtx);
    check(
        !str_contains($d1ListHtml, 's3cret') && !str_contains($d1ListHtml, 'abc123') && !str_contains($d1ListHtml, 'pw9')
            && str_contains($d1ListHtml, '<span class="source-url" title="' . $d1MaskedHtml . '">' . $d1MaskedHtml . '</span>')
            && str_contains($d1ListHtml, 'data-search="credch ' . $d1MaskedHtml . '"')
            && str_contains($d1ListHtml, '127.0.0.1:9554/live'),
        'd1 channel list masks source in text/title/data-search'
    );
    $d1PlainHtml = \Streaming\Http\View::channels(['channels' => [[
        'name' => 'plainch', 'channel_id' => 'plain', 'type' => 'transcode', 'desired' => 'on', 'observed' => 'STOPPED',
        'enabled' => false, 'digest' => 'd', 'source' => 'rtsp://127.0.0.1:554/live/plain', 'outputs' => [], 'quality' => null,
    ]]], $viewCtx);
    check(
        str_contains($d1PlainHtml, 'title="rtsp://127.0.0.1:554/live/plain"')
            && str_contains($d1PlainHtml, 'data-search="plainch rtsp://127.0.0.1:554/live/plain"'),
        'd1 channel list keeps plain source url unchanged'
    );
    $d1DashHtml = \Streaming\Http\View::dashboard([
        'stats' => ['total' => 1, 'running' => 0, 'degraded' => 0, 'failed' => 0, 'stopped' => 1, 'tasks_running' => 0, 'tasks_total' => 0],
        'channels' => [['name' => 'credch', 'type' => 'transcode', 'observed' => 'STOPPED', 'desired' => 'off', 'source' => $d1CredSource, 'outputs' => []]],
        'events' => [], 'alerts' => [],
    ], $viewCtx);
    check(
        !str_contains($d1DashHtml, 's3cret') && !str_contains($d1DashHtml, 'abc123')
            && str_contains($d1DashHtml, $d1MaskedHtml),
        'd1 dashboard channel row masks source'
    );
    $d1DetailData = [
        'name' => 'credch', 'tab' => 'overview',
        'channel' => ['channel_id' => 'cred', 'type' => 'transcode', 'desired_state' => 'on', 'observed_state' => 'STOPPED'],
        'config' => [
            'exists' => true, 'digest' => 'd', 'raw' => "#type transcode\n#inputs.0.url {$d1CredSource}\n",
            'inputs' => [['url' => $d1CredSource, 'protocol' => 'rtsp']], 'outputs' => [],
        ],
        'description' => '', 'tasks' => [], 'events' => [], 'runs' => [], 'sources' => [], 'outputs' => [],
        'logs' => [], 'previews' => [], 'playlist' => ['available' => false], 'plan' => null, 'plan_error' => '',
    ];
    $d1DetailHtml = \Streaming\Http\View::channelDetail($d1DetailData, $viewCtx);
    check(
        !str_contains($d1DetailHtml, 's3cret') && !str_contains($d1DetailHtml, 'abc123') && !str_contains($d1DetailHtml, 'pw9')
            && str_contains($d1DetailHtml, '输入 <b class="mono">' . $d1MaskedHtml . '</b>'),
        'd1 channel detail header masks source'
    );
    $d1SourcesData = $d1DetailData;
    $d1SourcesData['tab'] = 'sources';
    $d1SourcesData['sources'] = [[
        'id' => 's1', 'url' => $d1CredSource, 'state' => 'UNKNOWN', 'role' => '主源', 'priority' => 10,
        'proto' => 'rtsp', 'probe' => '—', 'probe_ms' => null, 'failures' => 0,
    ]];
    $d1SourcesHtml = \Streaming\Http\View::channelDetail($d1SourcesData, $viewCtx);
    check(
        !str_contains($d1SourcesHtml, 's3cret') && !str_contains($d1SourcesHtml, 'abc123')
            && str_contains($d1SourcesHtml, '<div class="source-url" title="' . $d1MaskedHtml . '">' . $d1MaskedHtml . '</div>'),
        'd1 sources tab masks source text and title'
    );
    $d1TransData = $d1DetailData;
    $d1TransData['tab'] = 'transcode';
    $d1TransData['plan'] = [
        'kind' => 'service', 'processes' => [[
            'role' => 'main', 'argv' => ['/usr/bin/ffmpeg', '-i', $d1CredSource, '-f', 'hls'], 'labels' => [],
        ]], 'warnings' => [], 'meta' => [],
    ];
    $d1TransHtml = \Streaming\Http\View::channelDetail($d1TransData, $viewCtx);
    check(
        !str_contains($d1TransHtml, 's3cret') && !str_contains($d1TransHtml, 'abc123')
            && str_contains($d1TransHtml, '-i ' . $d1MaskedHtml . ' -f hls'),
        'd1 transcode current plan argv masks credentials'
    );
    $d1EventData = $d1DetailData;
    $d1EventData['tab'] = 'events';
    $d1EventData['events'] = [[
        'kind' => 'source.switch', 'at' => time(), 'channel' => 'credch',
        'detail' => 'switched to ' . $d1CredSource,
    ]];
    $d1EventsHtml = \Streaming\Http\View::channelDetail($d1EventData, $viewCtx);
    check(
        !str_contains($d1EventsHtml, 's3cret') && !str_contains($d1EventsHtml, 'abc123')
            && str_contains($d1EventsHtml, 'switched to ' . $d1MaskedHtml),
        'd1 events detail masks credentials'
    );
    $d1ServicesHtml = \Streaming\Http\View::services([
        'services' => [[
            'id' => 'svc-cred', 'channel' => 'credch', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath',
            'path' => '/live/cred', 'url' => 'https://bob:topsecret@media.example/live/cred/playlist.m3u8?token=tok9',
            'access' => 'public', 'status' => 'active',
        ]],
        'total' => 1, 'active' => 1, 'ports' => 0, 'errors' => 0, 'source' => 'publish.json',
        'channels' => [['name' => 'credch', 'source' => $d1CredSource, 'outputs' => []]],
    ], $viewCtx);
    check(
        !str_contains($d1ServicesHtml, 'topsecret') && !str_contains($d1ServicesHtml, 'tok9')
            && !str_contains($d1ServicesHtml, 's3cret') && !str_contains($d1ServicesHtml, 'abc123')
            && str_contains($d1ServicesHtml, 'https://***:***@media.example/live/cred/playlist.m3u8?token=***'),
        'd1 services page rows and init data mask credentials'
    );
    $d1LegacyHtml = \Streaming\Http\LegacyView::list([[
        'name' => 'credch', 'type' => 'transcode', 'observed' => 'STOPPED', 'source' => $d1CredSource, 'outputs' => [],
    ]], '', $viewCtx);
    check(
        !str_contains($d1LegacyHtml, 's3cret') && !str_contains($d1LegacyHtml, 'abc123')
            && str_contains($d1LegacyHtml, $d1MaskedHtml),
        'd1 legacy channel list masks source'
    );

    // P1-5：旧 outputs[].publish.* 兼容读取；旧 root-compat/live-path 条目兼容映射与 /live/<id>.m3u8 别名。
    $legacyPublishRaw = "#type transcode\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/legacy-pub-out\n"
        . "#outputs.0.publish.mode root-compat\n#outputs.0.publish.root /\n#outputs.0.publish.storage.type tmpfs\n"
        . "#outputs.0.publish.storage.root /dev/shm/live\n#outputs.0.publish.storage.maxBytes 4G\n#outputs.0.publish.access.mode intranet\n";
    $legacyPublishErr = '';
    $legacyPublishPlan = null;
    try {
        $legacyPublishPlan = $planner->plan($loader->loadString($legacyPublishRaw, 'legacy-pub', ''), $context);
    } catch (\Throwable $e) {
        $legacyPublishErr = $e->getMessage();
    }
    check(
        $legacyPublishErr === '' && $legacyPublishPlan !== null && count($legacyPublishPlan->processes) === 1,
        'p1-5 legacy outputs.publish fields accepted',
        $legacyPublishErr
    );
    $legacyTarget = $tmp . '/legacy-pub-target';
    @mkdir($legacyTarget, 0700, true);
    $legacySite = $tmp . '/caddy/legacy-compat-site.caddy';
    @mkdir(dirname($legacySite), 0700, true);
    file_put_contents($legacySite, ":19999 {\n\troute {\n\t}\n}\n");
    $legacyFragment = new \Streaming\Kernel\PublishFragment($legacySite, $tmp . '/caddy/legacy-compat-rules');
    $legacyRootEntry = [
        'id' => 'legacy-root', 'channel' => 'demo', 'channel_id' => 'demo', 'kind' => 'HLS',
        'mode' => 'root-compat', 'target' => $legacyTarget, 'access' => 'intranet',
    ];
    $legacyRootRender = $legacyFragment->render([$legacyRootEntry]);
    check(
        str_contains($legacyRootRender['content'], 'handle_path /demo/*')
            && str_contains($legacyRootRender['content'], 'root * ' . $legacyTarget)
            && ($legacyRootRender['maps'][0]['url'] ?? '') === '/demo/playlist.m3u8'
            && str_contains($legacyRootRender['content'], '@tvaacc_'),
        'p1-5 legacy root-compat entry participates in compatibility mapping'
    );
    $legacyLiveEntry = array_merge($legacyRootEntry, ['id' => 'legacy-live', 'mode' => 'live-path']);
    $legacyLiveRender = $legacyFragment->render([$legacyLiveEntry]);
    $legacyLivePaths = \Streaming\Kernel\PublishFragment::entryPathsFor($legacyLiveEntry);
    check(
        str_contains($legacyLiveRender['content'], 'handle_path /live/demo/*')
            && str_contains($legacyLiveRender['content'], 'handle /live/demo.m3u8')
            && str_contains($legacyLiveRender['content'], 'rewrite * /playlist.m3u8')
            && ($legacyLiveRender['maps'][0]['alias']['path'] ?? '') === '/live/demo.m3u8'
            && in_array('/live/demo.m3u8', $legacyLivePaths, true),
        'p1-5 legacy live-path entry adds /live/<id>.m3u8 alias with access path'
    );

    // 阶段8：服务访问与 CIDR 访问控制。
    check(\Streaming\Kernel\AccessRule::inCidr('192.168.1.5', '192.168.1.0/24'), 'stage8 cidr match');
    check(!\Streaming\Kernel\AccessRule::inCidr('192.168.2.5', '192.168.1.0/24'), 'stage8 cidr no match');
    check(\Streaming\Kernel\AccessRule::allows('10.1.2.9', 'intranet'), 'stage8 intranet private allowed');
    check(!\Streaming\Kernel\AccessRule::allows('8.8.8.8', 'intranet'), 'stage8 intranet public denied');
    check(!\Streaming\Kernel\AccessRule::allows('10.1.2.9', 'custom', ['10.0.0.0/8'], ['10.1.2.0/24']), 'stage8 deny wins over allow');
    check(\Streaming\Kernel\AccessRule::allows('10.1.3.9', 'custom', ['10.0.0.0/8'], ['10.1.2.0/24']), 'stage8 allow outside deny');
    check(\Streaming\Kernel\AccessRule::normalizeList('10.0.0.0/8, 192.168.0.0/16') === ['10.0.0.0/8', '192.168.0.0/16'], 'stage8 normalize list');

    @mkdir($tmp . '/media', 0700, true);
    file_put_contents($tmp . '/tvlist/pub-ch.tvlist', "#type transcode\n#enabled false\n#inputs.0.url rtsp://x\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n#outputs.0.path {$tmp}/media/pub-out\n");
    $pubSaved = $setServer->handle([
        'request_id' => 'req-pub-1', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => ['channel' => 'pub-ch', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'access' => 'intranet'],
    ]);
    check(($pubSaved['ok'] ?? false) === true && ($pubSaved['data']['entry']['url'] ?? '') === '/live/pubch/playlist.m3u8', 'stage8 publish save');
    check(($pubSaved['data']['entry']['path'] ?? '') === '/live/pubch' && ($pubSaved['data']['entry']['channel_id'] ?? '') === 'pubch', 't445 publish path uses channel id');
    check(($pubSaved['data']['apply']['mode'] ?? '') === 'access_filter' && ($pubSaved['data']['entry']['applied_at'] ?? 0) > 0, 'stage8 publish save syncs fragment');
    $pubFile = $tmp . '/settings-config/publish.json';
    check(is_file($pubFile) && count((new \Streaming\Kernel\PublishRegistry($pubFile))->all()) === 1, 'stage8 publish persisted');
    check(glob($pubFile . '.staging-*') === [], 'stage8 publish no staging residue');

    $pubDup = $setServer->handle([
        'request_id' => 'req-pub-2', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => ['channel' => 'pub-ch', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'access' => 'intranet'],
    ]);
    check(($pubDup['code'] ?? '') === 'publish.invalid' && ($pubDup['status'] ?? 0) === 409, 'stage8 duplicate path rejected');

    $pubTest = $setServer->handle([
        'request_id' => 'req-pub-3', 'actor' => 'test', 'action' => 'publish.test',
        'payload' => ['ip' => '10.1.2.9', 'policy' => 'custom', 'allow' => '10.0.0.0/8', 'deny' => '10.1.2.0/24'],
    ]);
    check(($pubTest['data']['allowed'] ?? true) === false, 'stage8 publish test deny');

    $pubApply = $setServer->handle([
        'request_id' => 'req-pub-4', 'actor' => 'test', 'action' => 'publish.apply',
        'payload' => ['id' => 'svc-missing'],
    ]);
    check(($pubApply['code'] ?? '') === 'publish.not_found', 'stage8 apply unknown id 404');
    $pubApply2 = $setServer->handle([
        'request_id' => 'req-pub-5', 'actor' => 'test', 'action' => 'publish.apply',
        'payload' => ['id' => (string)($pubSaved['data']['entry']['id'] ?? '')],
    ]);
    check(
        ($pubApply2['ok'] ?? false) === true
        && ($pubApply2['data']['applied'] ?? false) === true
        && ($pubApply2['data']['groups'] ?? 0) >= 1
        && ($pubApply2['data']['mode'] ?? '') === 'access_filter',
        'stage8 apply syncs publish fragment',
        'groups=' . (int)($pubApply2['data']['groups'] ?? -1)
    );
    check($syncCalls !== [], 'stage8 publish sync invoked');

    $pubDel = $setServer->handle([
        'request_id' => 'req-pub-6', 'actor' => 'test', 'action' => 'publish.delete',
        'payload' => ['id' => (string)($pubSaved['data']['entry']['id'] ?? '')],
    ]);
    check(($pubDel['ok'] ?? false) === true, 'stage8 publish delete');

    // T2-22：发布片段与访问规则（纯文本渲染，不碰真实 Caddy）。
    @mkdir($tmp . '/caddy', 0700, true);
    $fragSite = $tmp . '/caddy/site.caddy';
    $siteTemplate = "http://:18100 {\n\troot * /tmp/public\n\n\troute {\n\t\t# 原有内容\n\t\trespond \"ok\"\n\t}\n}\n";
    file_put_contents($fragSite, $siteTemplate);
    $fragment = new \Streaming\Kernel\PublishFragment($fragSite, $tmp . '/caddy/rules');
    $baseEntry = ['id' => 'svc-demo-hls', 'channel' => 'demo', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/demo'];
    $pubRendered = $fragment->render([array_merge($baseEntry, ['access' => 'public'])], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
    check(str_contains($pubRendered['content'], \Streaming\Kernel\PublishFragment::REGION_BEGIN), 't222 fragment region inserted');
    check(str_contains($pubRendered['content'], 'respond "ok"') && str_contains($pubRendered['content'], 'root * /tmp/public'), 't222 fragment keeps original content');
    check(str_contains($pubRendered['content'], 'default_action allow') && str_contains($pubRendered['content'], 'name tva_access_'), 't222 public renders access filter');
    check(substr_count($pubRendered['content'], \Streaming\Kernel\PublishFragment::REGION_BEGIN) === 1, 't222 single managed region');
    check(count($pubRendered['rules']) === 1, 't222 one rules file per group');
    $publicRules = (string)array_values($pubRendered['rules'])[0];
    $publicRuleLines = array_values(array_filter(
        array_map('trim', preg_split('/\R/', $publicRules) ?: []),
        static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#')
    ));
    check($publicRuleLines === [], 't222 public rules empty');

    $intra = $fragment->render([array_merge($baseEntry, ['access' => 'intranet'])], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
    check(str_contains($intra['content'], 'default_action block'), 't222 intranet default block');
    $intraRules = (string)array_values($intra['rules'])[0];
    check(
        str_contains($intraRules, '10.0.0.0/8 allow')
        && str_contains($intraRules, '172.16.0.0/12 allow')
        && str_contains($intraRules, '192.168.0.0/16 allow')
        && str_contains($intraRules, '127.0.0.0/8 allow'),
        't222 intranet allows private ranges'
    );

    $customEntry = array_merge($baseEntry, ['access' => 'custom', 'allow' => ['203.0.113.0/24'], 'deny' => ['203.0.113.9/32']]);
    $custom = $fragment->render([$customEntry], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
    $customRules = (string)array_values($custom['rules'])[0];
    $denyAt = strpos($customRules, '203.0.113.9/32 block');
    $allowAt = strpos($customRules, '203.0.113.0/24 allow');
    check($denyAt !== false && $allowAt !== false && $denyAt < $allowAt, 't222 deny rule precedes allow');
    check(str_contains($custom['content'], 'default_action block'), 't222 custom default block');

    $fallbackRendered = $fragment->render([array_merge($baseEntry, ['access' => 'intranet'])], \Streaming\Kernel\PublishFragment::MODE_REMOTE_IP);
    check(!str_contains($fallbackRendered['content'], 'access {'), 't222 fallback omits access filter');
    check(str_contains($fallbackRendered['content'], 'not remote_ip') && str_contains($fallbackRendered['content'], 'respond'), 't222 fallback uses remote_ip');
    check($fallbackRendered['rules'] === [], 't222 fallback needs no rules file');

    check(!str_contains($fragment->replaceRegion($pubRendered['content'], ''), \Streaming\Kernel\PublishFragment::REGION_BEGIN), 't222 region removable');
    $badPath = $fragment->render([array_merge($baseEntry, ['access' => 'intranet', 'path' => '/live/../etc'])], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
    check($badPath['groups'] === [] && !str_contains($badPath['content'], 'tva-publish-access'), 't222 invalid path skipped');
    $portEntry = $fragment->render([array_merge($baseEntry, ['access' => 'intranet', 'mode' => 'dedicated-port'])], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
    check($portEntry['groups'] === [], 't222 dedicated port handled separately');

    // T2-22：apply 流程（备份 → 写片段/规则 → validate → 重启 → 自测 → 失败回滚）。
    $syncSite = $tmp . '/caddy/sync-site.caddy';
    $syncRules = $tmp . '/caddy/sync-rules';
    @mkdir($syncRules, 0700, true);
    $syncCaddy = $tmp . '/caddy/caddy-bin';
    $syncFrampp = $tmp . '/caddy/frampp-bin';
    file_put_contents($syncCaddy, "#!/bin/sh\n");
    file_put_contents($syncFrampp, "#!/bin/sh\n");
    $syncConfig = [
        'paths' => ['root' => $tmp . '/sync-app'],
        'publish' => [
            'site_fragment' => $syncSite,
            'caddyfile' => $tmp . '/caddy/Caddyfile',
            'caddy_bin' => $syncCaddy,
            'frampp_bin' => $syncFrampp,
            'rules_dir' => $syncRules,
            'port' => 18199,
        ],
    ];
    $syncEntry = ['id' => 'svc-demo-hls', 'channel' => 'demo', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/demo', 'access' => 'intranet', 'allow' => [], 'deny' => []];
    $resetSyncSite = static function () use ($syncSite, $syncRules): void {
        file_put_contents($syncSite, "http://:18100 {\n\troute {\n\t\trespond \"ok\"\n\t}\n}\n");
        foreach (glob($syncRules . '/tva-access-*.rules') ?: [] as $file) {
            @unlink($file);
        }
    };
    $resetSyncSite();
    $commands = [];
    $validateExit = 0;
    $applyExit = 0;
    $validateErr = '';
    $selfStatus = 200;
    $syncRun = static function (array $command) use (&$validateExit, &$applyExit, &$validateErr, &$commands): array {
        $commands[] = implode(' ', $command);
        if (in_array('validate', $command, true)) {
            return ['exit' => $validateExit, 'out' => '', 'err' => $validateErr];
        }
        return ['exit' => $applyExit, 'out' => '', 'err' => ''];
    };
    $syncHttp = static function (string $url) use (&$selfStatus): array {
        return ['status' => $selfStatus, 'body' => ''];
    };
    $noSleep = static function (int $us): void {};
    $synced = (new \Streaming\Kernel\PublishAccessSync($syncConfig, $syncRun, $syncHttp, $noSleep))->sync([$syncEntry], true);
    check(($synced['applied'] ?? false) === true && ($synced['mode'] ?? '') === 'access_filter' && ($synced['groups'] ?? 0) === 1, 't222 sync applied');
    $syncSiteBody = (string)file_get_contents($syncSite);
    check(str_contains($syncSiteBody, 'default_action block') && str_contains($syncSiteBody, 'tva_access_') && str_contains($syncSiteBody, 'respond "ok"'), 't222 sync writes managed region only');
    check(count(glob($syncRules . '/tva-access-*.rules')) === 1, 't222 sync writes rules file');
    check(is_dir((string)($synced['backup'] ?? '')) && is_file((string)$synced['backup'] . '/site.caddy'), 't222 sync backs up site');
    check(glob($syncSite . '.staging-*') === [], 't222 sync no staging residue');
    check(str_contains(implode("\n", $commands), 'validate') && str_contains(implode("\n", $commands), 'restart frankenphp'), 't222 sync validates then restarts');

    // validate 失败：不重启、恢复旧片段与规则。
    $resetSyncSite();
    $validateExit = 1;
    $validateErr = 'Error: adapting config: unrecognized directive: nope';
    $commands = [];
    $code = '';
    try {
        (new \Streaming\Kernel\PublishAccessSync($syncConfig, $syncRun, $syncHttp, $noSleep))->sync([$syncEntry], true);
    } catch (\Streaming\Kernel\PublishAccessException $e) {
        $code = $e->errorCode;
    }
    check($code === 'publish.invalid', 't222 validate failure blocks apply');
    check(!str_contains((string)file_get_contents($syncSite), 'tva-publish-access'), 't222 validate failure restores site');
    check(glob($syncRules . '/tva-access-*.rules') === [], 't222 validate failure leaves no rules');
    check(!str_contains(implode("\n", $commands), 'restart frankenphp'), 't222 validate failure does not restart');

    // 重启失败：恢复旧片段。
    $resetSyncSite();
    $validateExit = 0;
    $applyExit = 1;
    $code = '';
    try {
        (new \Streaming\Kernel\PublishAccessSync($syncConfig, $syncRun, $syncHttp, $noSleep))->sync([$syncEntry], true);
    } catch (\Streaming\Kernel\PublishAccessException $e) {
        $code = $e->errorCode;
    }
    check($code === 'publish.apply_failed', 't222 restart failure rolls back');
    check(!str_contains((string)file_get_contents($syncSite), 'tva-publish-access'), 't222 restart failure restores site');

    // 自测不一致：custom 策略不放行回环，但站点返回 200 → 回滚。
    $resetSyncSite();
    $applyExit = 0;
    $selfStatus = 200;
    $customSync = array_merge($syncEntry, ['access' => 'custom', 'allow' => ['203.0.113.0/24']]);
    $code = '';
    try {
        (new \Streaming\Kernel\PublishAccessSync($syncConfig, $syncRun, $syncHttp, $noSleep))->sync([$customSync], true);
    } catch (\Streaming\Kernel\PublishAccessException $e) {
        $code = $e->errorCode;
    }
    check($code === 'publish.selftest_failed', 't222 self-test mismatch rolls back');
    check(!str_contains((string)file_get_contents($syncSite), 'tva-publish-access'), 't222 self-test rollback restores site');

    // caddy-access 模块缺失：第一次 validate 报 unknown directive，自动退到 remote_ip。
    $resetSyncSite();
    $validateCalls = 0;
    $fallbackRun = static function (array $command) use (&$validateCalls, &$commands): array {
        $commands[] = implode(' ', $command);
        if (in_array('validate', $command, true)) {
            $validateCalls++;
            if ($validateCalls === 1) {
                return ['exit' => 1, 'out' => '', 'err' => 'Error: adapting config: unrecognized directive: access'];
            }
            return ['exit' => 0, 'out' => '', 'err' => ''];
        }
        return ['exit' => 0, 'out' => '', 'err' => ''];
    };
    $fallbackSync = (new \Streaming\Kernel\PublishAccessSync($syncConfig, $fallbackRun, $syncHttp, $noSleep))->sync([$syncEntry], true);
    check(($fallbackSync['mode'] ?? '') === 'remote_ip', 't222 fallback to remote_ip when module missing');
    $fallbackBody = (string)file_get_contents($syncSite);
    check(str_contains($fallbackBody, 'not remote_ip') && !str_contains($fallbackBody, 'access {'), 't222 fallback fragment written');

    // 延迟应用：defer 只写片段+校验、不重启；finalize 负责重启与自测。
    $resetSyncSite();
    $commands = [];
    $validateExit = 0;
    $applyExit = 0;
    $validateErr = '';
    $deferred = (new \Streaming\Kernel\PublishAccessSync($syncConfig, $syncRun, $syncHttp, $noSleep))->sync([$syncEntry], true, true);
    check(($deferred['pending'] ?? false) === true && ($deferred['applied'] ?? true) === false, 't222 defer returns pending');
    check(!str_contains(implode("\n", $commands), 'restart frankenphp'), 't222 defer does not restart');
    check(str_contains((string)file_get_contents($syncSite), 'tva-publish-access'), 't222 defer writes fragment');
    $finalized = (new \Streaming\Kernel\PublishAccessSync($syncConfig, $syncRun, $syncHttp, $noSleep))->finalize([$syncEntry], true, (string)($deferred['backup'] ?? ''));
    check(($finalized['applied'] ?? false) === true, 't222 finalize applies');
    check(str_contains(implode("\n", $commands), 'restart frankenphp'), 't222 finalize restarts');
    $applyExit = 1;
    $code = '';
    try {
        (new \Streaming\Kernel\PublishAccessSync($syncConfig, $syncRun, $syncHttp, $noSleep))->finalize([$syncEntry], true, (string)($deferred['backup'] ?? ''));
    } catch (\Streaming\Kernel\PublishAccessException $e) {
        $code = $e->errorCode;
    }
    check($code === 'publish.apply_failed', 't222 finalize failure rolls back');

    // 前置缺失：站点片段 / 可执行文件。
    $missingConfig = $syncConfig;
    $missingConfig['publish']['site_fragment'] = $tmp . '/caddy/does-not-exist.caddy';
    $code = '';
    try {
        (new \Streaming\Kernel\PublishAccessSync($missingConfig, $syncRun, $syncHttp, $noSleep))->sync([$syncEntry], true);
    } catch (\Streaming\Kernel\PublishAccessException $e) {
        $code = $e->errorCode;
    }
    check($code === 'publish.site_missing', 't222 missing site fragment fails');
    $missingConfig = $syncConfig;
    $missingConfig['publish']['caddy_bin'] = $tmp . '/caddy/no-caddy';
    $code = '';
    try {
        (new \Streaming\Kernel\PublishAccessSync($missingConfig, $syncRun, $syncHttp, $noSleep))->sync([$syncEntry], true);
    } catch (\Streaming\Kernel\PublishAccessException $e) {
        $code = $e->errorCode;
    }
    check($code === 'publish.tool_missing', 't222 missing caddy binary fails');

    // T4-45：发布路径映射（/live/<channel_id>/ → 入口输出目录，只读、受管区块）。
    $mapSite = $tmp . '/caddy/map-site.caddy';
    @mkdir($tmp . '/caddy/map-media/demo', 0700, true);
    file_put_contents($mapSite, "http://:18100 {\n\troute {\n\t\trespond \"ok\"\n\t}\n}\n");
    $mapFragment = new \Streaming\Kernel\PublishFragment($mapSite, $tmp . '/caddy/map-rules');
    $mapEntry = [
        'id' => 'svc-demo-hls', 'channel' => 'demo', 'channel_id' => 'demo', 'kind' => 'HLS',
        'mode' => 'frampp-subpath', 'path' => '/live/demo', 'target' => $tmp . '/caddy/map-media/demo',
    ];
    $mapRendered = $mapFragment->render([array_merge($mapEntry, ['access' => 'intranet'])], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
    check(str_contains($mapRendered['content'], \Streaming\Kernel\PublishFragment::REGION_MAP_BEGIN), 't445 map region inserted');
    check(
        str_contains($mapRendered['content'], 'handle_path /live/demo/*')
        && str_contains($mapRendered['content'], 'root * ' . $tmp . '/caddy/map-media/demo')
        && str_contains($mapRendered['content'], 'file_server'),
        't445 map binds root to output dir and serves files'
    );
    check((($mapRendered['maps'][0]['paths'] ?? []) === ['/live/demo', '/live/demo/*']), 't445 map path uses channel id');
    check(($mapRendered['maps'][0]['url'] ?? '') === '/live/demo/playlist.m3u8', 't445 map url canonical');
    check(($mapRendered['maps'][0]['channel_id'] ?? '') === 'demo', 't445 map carries channel id');

    file_put_contents($mapSite, (string)$mapRendered['content']);
    $mapRemoved = $mapFragment->render([], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
    check(
        !str_contains($mapRemoved['content'], \Streaming\Kernel\PublishFragment::REGION_MAP_BEGIN)
        && !str_contains($mapRemoved['content'], \Streaming\Kernel\PublishFragment::REGION_BEGIN)
        && str_contains($mapRemoved['content'], 'respond "ok"'),
        't445 regions removable without touching other content'
    );

    foreach (['admin', 'live', 'login', 'account', '../etc', 'ABCDE', 'abc'] as $badId) {
        $badRender = $mapFragment->render([array_merge($mapEntry, ['channel_id' => $badId])], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER);
        check($badRender['maps'] === [], 't445 reserved/invalid channel id rejected: ' . $badId);
    }
    check(\Streaming\Kernel\ChannelId::isValid('login') === false && \Streaming\Kernel\ChannelId::isValid('account') === false, 't445 reserved names extended');

    check(\Streaming\Kernel\PublishFragment::withinRoot($tmp . '/caddy/map-media/demo', $tmp . '/caddy/map-media'), 't445 target inside media root accepted');
    check(!\Streaming\Kernel\PublishFragment::withinRoot($tmp . '/outside', $tmp . '/caddy/map-media'), 't445 target outside media root rejected');
    @mkdir($tmp . '/outside', 0700, true);
    $linkCreated = @symlink($tmp . '/outside', $tmp . '/caddy/map-media/link');
    check($linkCreated && \Streaming\Kernel\PublishFragment::containsSymlink($tmp . '/caddy/map-media'), 't445 symlink in output dir detected');
    check($linkCreated && !\Streaming\Kernel\PublishFragment::withinRoot($tmp . '/caddy/map-media/link', $tmp . '/caddy/map-media'), 't445 symlink escape rejected');
    // T4-35：单码率兼容别名（master.m3u8 -> playlist.m3u8）在输出目录内，不应被当作越权链接拒绝。
    $aliasDir = $tmp . '/caddy/alias-media';
    @mkdir($aliasDir, 0700, true);
    file_put_contents($aliasDir . '/playlist.m3u8', "#EXTM3U\n");
    $aliasLink = @symlink('playlist.m3u8', $aliasDir . '/master.m3u8');
    check($aliasLink && !\Streaming\Kernel\PublishFragment::containsSymlink($aliasDir), 't435 master.m3u8 alias accepted in publish dir');
    $danglingDir = $tmp . '/caddy/dangling-media';
    @mkdir($danglingDir, 0700, true);
    $danglingLink = @symlink('playlist.m3u8', $danglingDir . '/master.m3u8');
    check($danglingLink && !\Streaming\Kernel\PublishFragment::containsSymlink($danglingDir), 't435 dangling same-dir alias accepted');
    // 2026-12-28：兼容别名只允许单段相对文件名；以下越界/多段/反斜杠/中间链接/自指全部拒绝。
    $aliasOutside = $tmp . '/caddy/alias-outside';
    @mkdir($aliasOutside, 0700, true);
    file_put_contents($aliasOutside . '/real.txt', 'secret');
    $escapeCases = [
        'relative-outside' => static fn (string $dir): bool => @symlink('../alias-outside/real.txt', $dir . '/foo.m3u8'),
        'absolute-outside' => static fn (string $dir): bool => @symlink($aliasOutside . '/real.txt', $dir . '/foo.m3u8'),
        'directory-outside' => static fn (string $dir): bool => @symlink('../alias-outside', $dir . '/bar'),
        'dangling-escape' => static fn (string $dir): bool => @symlink('../alias-outside/missing.m3u8', $dir . '/foo.m3u8'),
        'windows-drive-relative' => static fn (string $dir): bool => @symlink('C:x', $dir . '/foo.m3u8'),
    ];
    foreach ($escapeCases as $escapeName => $makeLink) {
        $escapeDir = $tmp . '/caddy/escape-' . $escapeName;
        @mkdir($escapeDir, 0700, true);
        $escapeLink = $makeLink($escapeDir);
        check($escapeLink && \Streaming\Kernel\PublishFragment::containsSymlink($escapeDir), 't435 escaping symlink rejected: ' . $escapeName);
    }
    // QA 绕过：反斜杠目录名 + ..；中间 symlink + ..；a\b/.. 指向目录自身；目标随后创建仍拒绝。
    $bsDir = $tmp . '/caddy/escape-backslash';
    @mkdir($bsDir . '/a\\b', 0700, true);
    $bsLink = @symlink('a\\b/../../outside/missing.m3u8', $bsDir . '/master.m3u8');
    $bsBefore = \Streaming\Kernel\PublishFragment::containsSymlink($bsDir);
    @mkdir($tmp . '/caddy/outside', 0700, true);
    file_put_contents($tmp . '/caddy/outside/missing.m3u8', 'LEAK');
    $bsAfter = \Streaming\Kernel\PublishFragment::containsSymlink($bsDir);
    check($bsLink && $bsBefore && $bsAfter, 't435 backslash+dotdot dangling escape rejected before and after target creation');
    $midDir = $tmp . '/caddy/escape-mid';
    @mkdir($midDir, 0700, true);
    $midLink = @symlink($aliasOutside, $midDir . '/mid');
    $midAlias = @symlink('mid/../outside/later2.txt', $midDir . '/master.m3u8');
    $midBefore = \Streaming\Kernel\PublishFragment::containsSymlink($midDir);
    @unlink($midDir . '/mid');
    $midAfterRemove = \Streaming\Kernel\PublishFragment::containsSymlink($midDir);
    @mkdir($tmp . '/caddy/outside', 0700, true);
    file_put_contents($tmp . '/caddy/outside/later2.txt', 'LEAK2');
    $midAfter = \Streaming\Kernel\PublishFragment::containsSymlink($midDir);
    check($midLink && $midAlias && $midBefore && $midAfterRemove && $midAfter, 't435 intermediate symlink with dotdot dangling escape rejected');
    $selfDir = $tmp . '/caddy/escape-self-dir';
    @mkdir($selfDir . '/a\\b', 0700, true);
    $selfDirLink = @symlink('a\\b/..', $selfDir . '/master.m3u8');
    check($selfDirLink && \Streaming\Kernel\PublishFragment::containsSymlink($selfDir), 't435 alias pointing to output directory itself rejected');
    $selfLinkDir = $tmp . '/caddy/escape-self-link';
    @mkdir($selfLinkDir, 0700, true);
    $selfLink = @symlink('master.m3u8', $selfLinkDir . '/master.m3u8');
    check($selfLink && \Streaming\Kernel\PublishFragment::containsSymlink($selfLinkDir), 't435 self-referencing alias rejected');
    $lateDir = $tmp . '/caddy/escape-late';
    @mkdir($lateDir, 0700, true);
    $lateLink = @symlink('../alias-outside/late.txt', $lateDir . '/foo.m3u8');
    $lateBefore = \Streaming\Kernel\PublishFragment::containsSymlink($lateDir);
    file_put_contents($aliasOutside . '/late.txt', 'LEAK3');
    $lateAfter = \Streaming\Kernel\PublishFragment::containsSymlink($lateDir);
    check($lateLink && $lateBefore && $lateAfter, 't435 dangling escape still rejected after target appears');
    $chainDir = $tmp . '/caddy/escape-chain';
    @mkdir($chainDir, 0700, true);
    $chainA = @symlink('b.m3u8', $chainDir . '/master.m3u8');
    $chainB = @symlink('../alias-outside/real.txt', $chainDir . '/b.m3u8');
    check($chainA && $chainB && \Streaming\Kernel\PublishFragment::containsSymlink($chainDir), 't435 symlink chain escaping output dir rejected');

    $probeUrl = '';
    $captureProbeHttp = static function (string $url) use (&$probeUrl): array {
        $probeUrl = $url;
        return ['status' => 404, 'body' => '', 'latency_ms' => 1];
    };
    (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', $captureProbeHttp, static function (int $us): void {}))
        ->probe(['kind' => 'HLS', 'mode' => 'frampp-subpath', 'url' => '/live/demo/playlist.m3u8']);
    check($probeUrl === 'http://127.0.0.1:18100/live/demo/playlist.m3u8', 't445 probe url matches mapping');

    // 控制面：非规范路径拒绝、输出目录越界拒绝。
    $badPathSave = $setServer->handle([
        'request_id' => 'req-t445-path', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => ['channel' => 'pub-ch', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/pub-ch', 'access' => 'public'],
    ]);
    check(($badPathSave['code'] ?? '') === 'publish.invalid' && ($badPathSave['status'] ?? 0) === 422, 't445 non-canonical path rejected');

    file_put_contents($tmp . '/tvlist/bad-target.tvlist', "#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.path {$tmp}/outside\n");
    $badTargetSave = $setServer->handle([
        'request_id' => 'req-t445-target', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => ['channel' => 'bad-target', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'access' => 'public'],
    ]);
    check(
        ($badTargetSave['code'] ?? '') === 'publish.invalid'
        && str_contains((string)($badTargetSave['message'] ?? ''), '媒体根目录'),
        't445 target outside media root rejected by control plane'
    );

    $pubHtml = \Streaming\Http\View::services([
        'services' => [['id' => 'svc-1', 'channel' => 'pub-ch', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/pub-ch', 'url' => '/live/pub-ch/playlist.m3u8', 'access' => 'custom', 'allow' => ['10.0.0.0/8'], 'deny' => ['10.1.2.0/24'], 'status' => 'pending']],
        'total' => 1, 'active' => 0, 'ports' => 0, 'errors' => 0, 'source' => 'publish.json',
        'channels' => [['name' => 'pub-ch', 'outputs' => []]],
    ], $viewCtx);
    check(str_contains($pubHtml, 'data-action="publish-new"') && str_contains($pubHtml, 'publish-init'), 'stage8 services page actions');
    check(str_contains($pubHtml, 'data-action="publish-test"') && str_contains($pubHtml, 'deny 优先'), 'stage8 services test box');

    // T4-19：正式页面不暴露开发者内容（argv / sha256 / 内部路径 / 监听地址），仅诊断折叠区保留。
    $chListHtml = \Streaming\Http\View::channels(['channels' => [[
        'name' => 'cctv1', 'type' => 'transcode', 'observed' => 'RUNNING', 'desired' => 'on',
        'source' => 'rtsp://x', 'outputs' => [], 'digest' => str_repeat('a', 64),
    ]]], $viewCtx);
    check(!str_contains($chListHtml, '<th>配置</th>') && !str_contains($chListHtml, str_repeat('a', 10)), 't419 channel list no digest');

    $detailHtml = \Streaming\Http\View::channelDetail([
        'name' => 'cctv1', 'tab' => 'overview',
        'channel' => ['observed_state' => 'RUNNING', 'desired_state' => 'on', 'type' => 'transcode'],
        'config' => ['exists' => true, 'raw' => '', 'digest' => str_repeat('b', 64)],
        'tasks' => [], 'events' => [], 'runs' => [], 'sources' => [], 'outputs' => [],
        'logs' => [], 'previews' => [], 'playlist' => ['available' => false],
        'plan' => null, 'plan_error' => '',
    ], $viewCtx);
    check(!str_contains($detailHtml, 'digest <b>'), 't419 detail header no digest');

    $configHtml = \Streaming\Http\View::channelDetail(array_merge([
        'name' => 'cctv1', 'tab' => 'config',
        'config' => ['exists' => true, 'raw' => "#type transcode\n", 'digest' => str_repeat('c', 64)],
        'plan' => ['kind' => 'service', 'digest' => str_repeat('c', 64), 'processes' => [
            ['role' => 'main', 'argv' => ['ffmpeg', '-i', 'x'], 'labels' => ['a' => 'b']],
        ], 'warnings' => [], 'meta' => []],
    ]), $viewCtx);
    check(!str_contains($configHtml, 'sha256:'), 't419 config no sha256 chip');
    check(str_contains($configHtml, '<details class="diag">') && str_contains($configHtml, '诊断信息'), 't419 config argv in diag');

    $transHtml = \Streaming\Http\View::channelDetail(array_merge([
        'name' => 'cctv1', 'tab' => 'transcode',
        'plan' => ['kind' => 'service', 'digest' => str_repeat('d', 64), 'processes' => [
            ['role' => 'main', 'argv' => ['ffmpeg', '-i', 'x'], 'labels' => []],
        ], 'warnings' => [], 'meta' => ['merge_units' => [['profile' => 'h264-720', 'outputs' => 1]]]],
    ]), $viewCtx);
    check(str_contains($transHtml, '<details class="diag">'), 't419 transcode argv in diag');
    check(str_contains($transHtml, '转码单元') && str_contains($transHtml, '合并单元'), 't419 transcode keeps units');

    $sysDiag = \Streaming\Http\View::system([
        'state' => ['channels' => 1, 'tasks' => 2, 'integrity' => 'ok', 'path' => '/opt/x.sqlite'],
        'capabilities' => ['available' => true], 'listen' => 'unix:///var/run/x.sock',
        'paths' => ['root' => '/opt/app'], 'runtime' => ['tick_ms' => 1000],
    ], $viewCtx);
    check(str_contains($sysDiag, '<details class="diag">') && str_contains($sysDiag, '诊断信息'), 't419 system diag block');
    $visibleSys = preg_replace('#<details.*?</details>#s', '', $sysDiag);
    check(!str_contains((string)$visibleSys, 'unix://') && !str_contains((string)$visibleSys, '/opt/app'), 't419 system paths only in diag');

    // T4-19 补充：概览的 plan digest 与 task spec_hash 也不得展示。
    $overviewHtml = \Streaming\Http\View::channelDetail([
        'name' => 'cctv1', 'tab' => 'overview',
        'channel' => ['observed_state' => 'RUNNING', 'desired_state' => 'on', 'type' => 'transcode'],
        'config' => ['exists' => true, 'raw' => '', 'digest' => ''],
        'tasks' => [['role' => 'main', 'id' => 'cctv1:main', 'state' => 'RUNNING', 'pid' => 1, 'attempts' => 0, 'spec_hash' => str_repeat('e', 40)]],
        'events' => [], 'runs' => [], 'sources' => [], 'outputs' => [], 'logs' => [], 'previews' => [],
        'playlist' => ['available' => false],
        'plan' => ['kind' => 'service', 'digest' => str_repeat('f', 64), 'processes' => [['role' => 'main']], 'warnings' => [], 'meta' => []],
        'plan_error' => '',
    ], $viewCtx);
    check(!str_contains($overviewHtml, str_repeat('f', 16)) && !str_contains($overviewHtml, str_repeat('e', 10)), 't419 overview no digest or spec_hash');
    check(str_contains($overviewHtml, '类型') && str_contains($overviewHtml, '进程'), 't419 overview keeps kind/process');

    // T4-20~23：兼容模式与修改密码。
    $legacyHtml = \Streaming\Http\LegacyView::list([
        ['name' => 'cctv1', 'type' => 'transcode', 'observed' => 'RUNNING', 'desired' => 'on', 'source' => 'rtsp://x', 'outputs' => [['type' => 'hls', 'name' => 'hls']]],
    ], '', ['csrf' => 'tok', 'user' => 'admin']);
    check(preg_match('/[\x{4e00}-\x{9fff}]/u', $legacyHtml) !== 1, 't420 legacy english only');
    foreach (['Start', 'Stop', 'Log', 'Edit', 'Del', '/legacy/assets/style.css', 'Home/New UI'] as $needle) {
        check(str_contains($legacyHtml, $needle), 't420 legacy has ' . $needle);
    }
    check(str_contains($legacyHtml, 'value="tok"'), 't420 legacy csrf inlined');
    check(str_contains($legacyHtml, '/legacy/del/cctv1'), 't420 legacy del action');

    $legacyAdd = \Streaming\Http\LegacyView::addForm('', '', "#type transcode\n", ['csrf' => 'tok', 'user' => 'admin']);
    check(str_contains($legacyAdd, 'name="raw"') && str_contains($legacyAdd, '/legacy/add'), 't421 legacy add form');
    $legacyEdit = \Streaming\Http\LegacyView::editForm('cctv1', "#type transcode\n", 'd', '', ['csrf' => 'tok', 'user' => 'admin']);
    check(str_contains($legacyEdit, 'name="if_digest"') && str_contains($legacyEdit, '/legacy/edit/cctv1'), 't421 legacy edit form');
    $legacyLogs = \Streaming\Http\LegacyView::logs('cctv1', "line1\nline2", ['csrf' => 'tok', 'user' => 'admin']);
    check(str_contains($legacyLogs, 'line1') && preg_match('/[\x{4e00}-\x{9fff}]/u', $legacyLogs) !== 1, 't422 legacy logs english');

    $loginHtml = \Streaming\Http\View::login('', 'c', false);
    check(str_contains($loginHtml, 'bin/tvatask user:passwd') && str_contains($loginHtml, '<summary>?</summary>'), 't423 login help hint');
    $changedLogin = \Streaming\Http\View::login('', 'c', true);
    check(str_contains($changedLogin, '密码已修改'), 't423 login changed notice');
    $accountHtml = \Streaming\Http\View::accountPassword('', ['csrf' => 'tok', 'user' => 'admin', 'online' => true]);
    check(str_contains($accountHtml, 'name="current"') && str_contains($accountHtml, 'name="confirm"') && str_contains($accountHtml, 'value="tok"'), 't423 account password form');

    // user.passwd：错误旧密码 401、弱密码 422、成功后旧口令失效新口令可用。
    $pwPath = $tmp . '/admin-user.json';
    $pwStore = new \Streaming\Http\AdminUserStore($pwPath);
    $pwStore->init('admin', 'initial-pass-1');
    $pwBefore = $pwStore->authVersion();
    $wrongOld = $setServer->handle([
        'request_id' => 'req-passwd-wrong', 'actor' => 'test', 'action' => 'user.passwd',
        'payload' => ['username' => 'admin', 'current' => 'not-the-pass', 'password' => 'another-pass-9'],
    ]);
    check(($wrongOld['code'] ?? '') === 'auth.invalid' && ($wrongOld['status'] ?? 0) === 401, 't423 passwd wrong old rejected');
    $weak = $setServer->handle([
        'request_id' => 'req-passwd-weak', 'actor' => 'test', 'action' => 'user.passwd',
        'payload' => ['username' => 'admin', 'current' => 'initial-pass-1', 'password' => 'short'],
    ]);
    check(($weak['code'] ?? '') === 'auth.weak' && ($weak['status'] ?? 0) === 422, 't423 passwd weak rejected');
    $changed = $setServer->handle([
        'request_id' => 'req-passwd-ok', 'actor' => 'test', 'action' => 'user.passwd',
        'payload' => ['username' => 'admin', 'current' => 'initial-pass-1', 'password' => 'another-pass-9'],
    ]);
    check(($changed['ok'] ?? false) === true && ($changed['data']['auth_version'] ?? 0) === $pwBefore + 1, 't423 passwd version bumped');
    $pwAfter = new \Streaming\Http\AdminUserStore($pwPath);
    check(!$pwAfter->verify('admin', 'initial-pass-1') && $pwAfter->verify('admin', 'another-pass-9'), 't423 passwd old invalid new valid');
    check(!str_contains((string)file_get_contents($pwPath), 'another-pass-9'), 't423 passwd no plaintext');

    // T4-31/32：频道 ID。
    check(\Streaming\Kernel\ChannelId::isValid('demo'), 't431 id valid');
    check(!\Streaming\Kernel\ChannelId::isValid('abc'), 't431 id too short');
    check(!\Streaming\Kernel\ChannelId::isValid('abcdefghijklm'), 't431 id too long');
    check(!\Streaming\Kernel\ChannelId::isValid('ABC1'), 't431 id uppercase rejected');
    check(!\Streaming\Kernel\ChannelId::isValid('admin') && !\Streaming\Kernel\ChannelId::isValid('live'), 't431 reserved rejected');
    $derived = \Streaming\Kernel\ChannelId::derive('CCTV 1 高清', static fn (string $c): bool => false);
    check(strlen($derived) >= 4 && strlen($derived) <= 12 && \Streaming\Kernel\ChannelId::isValid($derived), 't431 derive from cjk name');
    $collision = \Streaming\Kernel\ChannelId::derive('demo', static fn (string $c): bool => $c === 'demo');
    check($collision !== 'demo' && \Streaming\Kernel\ChannelId::isValid($collision), 't431 derive avoids collision');
    $adminName = \Streaming\Kernel\ChannelId::derive('admin', static fn (string $c): bool => false);
    check($adminName !== 'admin', 't431 derive avoids reserved');

    $idStore = StateStore::open($tmp . '/id-state.sqlite');
    $idStore->upsertChannel('alpha', 'transcode', 'd1', true);
    $idStore->upsertChannel('beta', 'transcode', 'd2', false);
    $alphaRow = $idStore->getChannel('alpha');
    $betaRow = $idStore->getChannel('beta');
    check(($alphaRow['channel_id'] ?? '') !== '' && ($betaRow['channel_id'] ?? '') !== '', 't431 channel rows get ids');
    check(($alphaRow['channel_id'] ?? '') !== ($betaRow['channel_id'] ?? ''), 't431 channel ids unique');
    $alphaId = (string)$alphaRow['channel_id'];
    $idStore->upsertChannel('alpha', 'transcode', 'd1b', true);
    check((string)$idStore->getChannel('alpha')['channel_id'] === $alphaId, 't431 existing id preserved');
    $idStore->upsertChannel('gamma', 'transcode', 'd3', false, 'customid');
    check((string)$idStore->getChannel('gamma')['channel_id'] === 'customid', 't431 explicit id kept');
    $idColumns = array_column($idStore->pdo()->query('PRAGMA index_list(channels)')->fetchAll(), 'name');
    check(in_array('idx_channels_channel_id', $idColumns, true), 't431 unique index exists');

    // T4-43：发布入口真实探针。
    $probeDir = $tmp . '/publish/hls';
    @mkdir($probeDir, 0700, true);
    file_put_contents($probeDir . '/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nseg1.ts\n");
    file_put_contents($probeDir . '/seg1.ts', 'x');
    $okHttp = static fn (string $url): array => ['status' => 200, 'body' => "#EXTM3U\n#EXTINF:2,\nseg1.ts\n", 'latency_ms' => 12.4];
    $prober = new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', $okHttp, static function (int $us): void {});
    $valid = $prober->probe(['kind' => 'HLS', 'mode' => 'frampp-subpath', 'url' => '/live/demo/playlist.m3u8', 'target' => $probeDir, 'segment' => '2']);
    check($valid['state'] === 'valid' && $valid['http_status'] === 200, 't443 probe valid hls');

    $notFound = (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', static fn (string $u): array => ['status' => 404, 'body' => '', 'latency_ms' => 3], static function (int $us): void {}))
        ->probe(['kind' => 'HLS', 'mode' => 'frampp-subpath', 'url' => '/x.m3u8', 'target' => $probeDir, 'segment' => '2']);
    check($notFound['state'] === 'invalid' && $notFound['http_status'] === 404 && str_contains($notFound['reason'], '404'), 't443 probe 404 invalid');

    $staleDir = $tmp . '/publish/stale';
    @mkdir($staleDir, 0700, true);
    file_put_contents($staleDir . '/playlist.m3u8', "#EXTM3U\n");
    file_put_contents($staleDir . '/seg1.ts', 'x');
    @touch($staleDir . '/playlist.m3u8', time() - 60);
    @touch($staleDir . '/seg1.ts', time() - 60);
    $stale = (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', $okHttp, static function (int $us): void {}))
        ->probe(['kind' => 'HLS', 'mode' => 'frampp-subpath', 'url' => '/live/x/playlist.m3u8', 'target' => $staleDir, 'segment' => '2']);
    check($stale['state'] === 'invalid' && str_contains($stale['reason'], '过期'), 't443 probe stale segments');

    $down = (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', static fn (string $u): array => ['status' => 0, 'body' => '', 'latency_ms' => 2000], static function (int $us): void {}))
        ->probe(['kind' => 'HLS', 'mode' => 'frampp-subpath', 'url' => '/live/x/playlist.m3u8', 'target' => $probeDir, 'segment' => '2']);
    check($down['state'] === 'invalid' && $down['http_status'] === null, 't443 probe connection failed');

    $dashEmpty = (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', static fn (string $u): array => ['status' => 200, 'body' => '', 'latency_ms' => 5], static function (int $us): void {}))
        ->probe(['kind' => 'DASH', 'mode' => 'frampp-subpath', 'url' => '/x/manifest.mpd']);
    check($dashEmpty['state'] === 'invalid' && str_contains($dashEmpty['reason'], 'manifest'), 't443 probe dash empty');

    $filePath = $tmp . '/publish/grow.bin';
    file_put_contents($filePath, 'abc');
    $growSleeper = static function (int $us) use ($filePath): void {
        file_put_contents($filePath, 'def', FILE_APPEND);
    };
    $fileOk = (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', null, $growSleeper))
        ->probe(['kind' => 'FILE', 'mode' => 'frampp-subpath', 'url' => '/x.bin', 'target' => $filePath]);
    check($fileOk['state'] === 'valid', 't443 probe file growing');
    $fileMissing = (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', null, static function (int $us): void {}))
        ->probe(['kind' => 'FILE', 'mode' => 'frampp-subpath', 'url' => '/x.bin', 'target' => $tmp . '/publish/nope.bin']);
    check($fileMissing['state'] === 'invalid', 't443 probe file missing');
    $unpublished = (new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', null, static function (int $us): void {}))
        ->probe(['kind' => 'HLS', 'mode' => 'none', 'url' => '']);
    check($unpublished['state'] === 'unpublished', 't443 probe unpublished');

    // T3-06：分协议源探测（真实 TCP 握手，桩服务模拟 RTSP/RTMP/HTTP）。
    $probePort = freePort();
    $probeProc = startProbeServer($probePort, $tmp . '/probe-server.log');
    $probeReady = false;
    for ($i = 0; $i < 60; $i++) {
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $probePort, $errno, $errstr, 0.2);
        if (is_resource($sock)) {
            fclose($sock);
            $probeReady = true;
            break;
        }
        usleep(100000);
    }
    check($probeReady, 't306 probe stub ready', (string)@file_get_contents($tmp . '/probe-server.log'));
    $prober = new \Streaming\Kernel\SourceProbe();
    $httpProbe = $prober->probe('http://127.0.0.1:' . $probePort . '/live.ts', 'http', 2000);
    check($httpProbe['ok'] === true && $httpProbe['protocol'] === 'http', 't306 http-ts probe ok', $httpProbe['reason']);
    $hlsProbe = $prober->probe('http://127.0.0.1:' . $probePort . '/index.m3u8', null, 2000);
    check($hlsProbe['ok'] === true && $hlsProbe['protocol'] === 'hls', 't306 hls probe ok', $hlsProbe['reason']);
    $rtspProbe = $prober->probe('rtsp://127.0.0.1:' . $probePort . '/live/test', 'rtsp', 2000);
    check($rtspProbe['ok'] === true && $rtspProbe['protocol'] === 'rtsp', 't306 rtsp probe ok', $rtspProbe['reason']);
    $rtmpProbe = $prober->probe('rtmp://127.0.0.1:' . $probePort . '/live/test', 'rtmp', 2000);
    check($rtmpProbe['ok'] === true && $rtmpProbe['protocol'] === 'rtmp', 't306 rtmp probe ok', $rtmpProbe['reason']);
    $udpProbe = $prober->probe('udp://@239.1.1.1:5000', 'udp', 500);
    check($udpProbe['ok'] === true && $udpProbe['skipped'] === true, 't306 udp probe skipped');
    $srtProbe = $prober->probe('srt://127.0.0.1:9000', 'srt', 500);
    check($srtProbe['skipped'] === true, 't306 srt probe skipped');
    $localFile = $tmp . '/probe-sample.ts';
    file_put_contents($localFile, str_repeat("\x47", 188));
    check($prober->probe($localFile, 'file', 500)['ok'] === true, 't306 file probe ok');
    $emptyFile = $tmp . '/probe-empty.ts';
    file_put_contents($emptyFile, '');
    check($prober->probe($emptyFile, 'file', 500)['ok'] === false, 't306 empty file rejected');
    $deadPort = freePort();
    $deadProbe = $prober->probe('http://127.0.0.1:' . $deadPort . '/live.ts', 'http', 800);
    check($deadProbe['ok'] === false && $deadProbe['ms'] < 2000, 't306 closed port fails fast', 'ms=' . $deadProbe['ms']);
    // T3-02/T3-07：源池选择、失败退避、判死抑制与切源决策。
    $poolStore = StateStore::open($tmp . '/source-pool.sqlite');
    $poolDir = $tmp . '/source-tvlist';
    @mkdir($poolDir, 0700, true);
    $poolRaw = "#type transcode\n#enabled true\n#failover.mode failover\n"
        . "#inputs.0.url http://127.0.0.1:" . $probePort . "/primary.ts\n#inputs.0.priority 100\n"
        . "#inputs.1.url http://127.0.0.1:" . $probePort . "/backup.ts\n#inputs.1.priority 50\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
        . "#outputs.0.path {$tmp}/pool-media\n#outputs.0.segment 2\n";
    file_put_contents($poolDir . '/pool.tvlist', $poolRaw);
    $poolConfig = (new \Streaming\Kernel\ConfigLoader())->loadString($poolRaw, 'pool', $poolDir . '/pool.tvlist');
    $poolManager = new \Streaming\Kernel\SourceManager($poolStore);
    $poolSources = $poolManager->sync('pool', $poolConfig);
    check(count($poolSources) === 2, 't302 source pool sync', 'count=' . count($poolSources));
    check((int)$poolSources[0]['priority'] === 100, 't302 pool ordered by priority');
    $poolActive = $poolManager->active('pool');
    check($poolActive !== null && str_contains((string)$poolActive['url'], 'primary.ts'), 't302 active is highest priority');

    // 探测成功：HEALTHY，失败计数清零。
    $probeOk = $poolManager->probeSource($poolSources[0], 1500);
    check($probeOk['ok'] === true, 't302 probe healthy source', $probeOk['reason']);
    $afterOk = $poolStore->getSource((int)$poolSources[0]['id']);
    check(($afterOk['last_state'] ?? '') === 'HEALTHY' && (int)($afterOk['fail_count'] ?? -1) === 0, 't302 healthy state stored');

    // 探测失败两次（指向关闭端口）：第二次判死并进入抑制窗口。
    $deadUrl = 'http://127.0.0.1:' . freePort() . '/gone.ts';
    $poolStore->updateSource((int)$poolSources[1]['id'], ['url' => $deadUrl, 'fail_count' => 0]);
    $deadRow = $poolStore->getSource((int)$poolSources[1]['id']);
    $firstFail = $poolManager->probeSource($deadRow, 600);
    $secondFail = $poolManager->probeSource($poolStore->getSource((int)$poolSources[1]['id']), 600);
    check($firstFail['ok'] === false && $secondFail['ok'] === false, 't302 dead source probe fails');
    $deadAfter = $poolStore->getSource((int)$poolSources[1]['id']);
    check(($deadAfter['last_state'] ?? '') === 'DEAD', 't302 two failures mark dead');
    check((int)($deadAfter['suppress_until'] ?? 0) > time(), 't302 dead source suppressed');
    check((int)($deadAfter['next_retry_at'] ?? 0) > time(), 't302 dead source backs off');

    // 抑制期内不会被选为当前源；解除抑制后恢复。
    $poolStore->updateSource((int)$poolSources[1]['id'], ['suppress_until' => null, 'next_retry_at' => null]);
    $poolStore->updateSource((int)$poolSources[0]['id'], ['suppress_until' => time() + 60]);
    $suppressedActive = $poolManager->active('pool');
    check(
        $suppressedActive !== null && !str_contains((string)$suppressedActive['url'], 'primary.ts'),
        't302 suppressed source skipped'
    );
    $poolStore->updateSource((int)$poolSources[0]['id'], ['suppress_until' => null]);
    $restoredActive = $poolManager->active('pool');
    check(str_contains((string)($restoredActive['url'] ?? ''), 'primary.ts'), 't302 suppression expiry restores source');

    // 切源决策：标记当前源 DEAD 并挑下一个；预算与候选探测有记录。
    // 先把备源恢复到可用地址并清空抑制/退避，确保切换目标确实可用。
    $backupUrl = 'http://127.0.0.1:' . $probePort . '/backup.ts';
    $poolStore->updateSource((int)$poolSources[1]['id'], [
        'url' => $backupUrl,
        'suppress_until' => null,
        'next_retry_at' => null,
        'fail_count' => 0,
        'last_state' => 'HEALTHY',
    ]);
    $poolStore->updateSource((int)$poolSources[0]['id'], [
        'suppress_until' => null,
        'next_retry_at' => null,
        'fail_count' => 0,
        'last_state' => 'HEALTHY',
    ]);
    check(
        str_contains((string)($poolManager->active('pool')['url'] ?? ''), 'primary.ts'),
        't302 primary active before switch'
    );
    $decision = $poolManager->decideSwitch('pool', 1500);
    check($decision['switch'] === true, 't302 decide switch to backup', (string)json_encode($decision['to']['url'] ?? ''));
    check(
        str_contains((string)($decision['from']['url'] ?? ''), 'primary.ts')
            && str_contains((string)($decision['to']['url'] ?? ''), 'backup.ts'),
        't302 switch from/to recorded'
    );
    check((int)($decision['probe']['elapsed_ms'] ?? -1) <= 2000, 't302 probe within budget');

    // 计划层接管：planChannel 使用池里的当前源，而不是 tvlist 的第一条。
    $poolEngine = new \Streaming\Kernel\ReconcileEngine(
        store: $poolStore,
        loader: new \Streaming\Kernel\ConfigLoader(),
        planner: new Planner(PluginRegistry::fromFile($root . '/config/plugins.php'), new \Streaming\Kernel\ConfigValidator()),
        preflight: new PreflightRunner(),
        supervisor: new Supervisor($poolStore, new ProcessBackend($tmp . '/pool-logs', $tmp . '/pool-media')),
        context: $context,
        tvlistDir: $poolDir,
        skipPreflight: true,
    );
    $poolPlan = $poolEngine->planChannel('pool');
    $poolArgv = $poolPlan['plan']->processes[0]->argv;
    $poolArgvText = implode(' ', array_map(static fn ($v): string => (string)$v, $poolArgv));
    check(str_contains($poolArgvText, 'backup.ts'), 't302 plan uses active pool source', substr($poolArgvText, 0, 200));
    check(!str_contains($poolArgvText, 'primary.ts'), 't302 plan drops dead source url');
    stopHttpServer($probeProc);

    // W38（T6-01）：默认 HLS argv 逐字节不变；fmp4 才追加切片容器参数；LL-HLS 非法组合/不支持要报错。
    $w38Loader = new \Streaming\Kernel\ConfigLoader();
    $w38Base = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#inputs.0.test.timecode false\n#outputs.0.name hls\n#outputs.0.type hls\n"
        . "#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w38-hls\n#outputs.0.segment 2\n#outputs.0.list 6\n";
    $w38Plan = $planner->plan($w38Loader->loadString($w38Base, 'w38base'), $context);
    $w38Argv = $w38Plan->processes[0]->argv;
    $hlsAt = array_search('-hls_time', $w38Argv, true);
    $hlsTail = $hlsAt === false ? [] : array_slice($w38Argv, $hlsAt - 2);
    check(
        $hlsTail === [
            '-f', 'hls', '-hls_time', '2', '-hls_init_time', '1', '-hls_list_size', '6',
            '-hls_flags', 'omit_endlist+delete_segments+temp_file+independent_segments',
            '-hls_delete_threshold', '3',
            '-hls_start_number_source', 'epoch',
            '-hls_segment_filename', $tmp . '/w38-hls/%06d.ts', $tmp . '/w38-hls/playlist.m3u8',
        ],
        'w65 default hls argv has delete_segments and threshold',
        implode(' ', $hlsTail)
    );

    $fmp4Plan = $planner->plan($w38Loader->loadString($w38Base . "#hls.segmentType fmp4\n", 'w38fmp4'), $context);
    $fmp4Argv = $fmp4Plan->processes[0]->argv;
    $fmp4At = array_search('-hls_time', $fmp4Argv, true);
    $fmp4Tail = $fmp4At === false ? [] : array_slice($fmp4Argv, $fmp4At - 2);
    check(
        $fmp4Tail === [
            '-f', 'hls', '-hls_time', '2', '-hls_init_time', '1', '-hls_list_size', '6',
            '-hls_flags', 'omit_endlist+delete_segments+temp_file+independent_segments',
            '-hls_delete_threshold', '3',
            '-hls_start_number_source', 'epoch',
            '-hls_segment_type', 'fmp4', '-hls_fmp4_init_filename', 'init.mp4',
            '-hls_segment_filename', $tmp . '/w38-hls/%06d.m4s', $tmp . '/w38-hls/playlist.m3u8',
        ],
        'w65 fmp4 hls argv has delete_segments',
        implode(' ', $fmp4Tail)
    );

    $llMpegtsError = '';
    try {
        $planner->plan($w38Loader->loadString($w38Base . "#hls.lowLatency on\n", 'w38ll1'), $context);
    } catch (\Throwable $e) {
        $llMpegtsError = $e->getMessage();
    }
    check(str_contains($llMpegtsError, 'hls.segmentType=fmp4'), 'w38 ll-hls requires fmp4', $llMpegtsError);

    $llUnsupportedError = '';
    try {
        $planner->plan($w38Loader->loadString($w38Base . "#hls.segmentType fmp4\n#hls.lowLatency on\n", 'w38ll2'), $context);
    } catch (\Throwable $e) {
        $llUnsupportedError = $e->getMessage();
    }
    // 本机 ffmpeg 无 -hls_part：必须明确报“不支持”，不能假装通过。
    check(
        str_contains($llUnsupportedError, '不支持 LL-HLS') || $llUnsupportedError === '',
        'w38 ll-hls unsupported handled explicitly',
        $llUnsupportedError !== '' ? $llUnsupportedError : 'ffmpeg 支持 LL-HLS，走正常参数路径'
    );
    if ($llUnsupportedError === '') {
        $llPlan = $planner->plan($w38Loader->loadString($w38Base . "#hls.segmentType fmp4\n#hls.lowLatency on\n", 'w38ll3'), $context);
        check(in_array('-hls_part', $llPlan->processes[0]->argv, true), 'w38 ll-hls part arg when supported');
    } else {
        check(true, 'w38 ll-hls part arg when supported (skipped: ffmpeg 不支持)');
    }

    // W38（T6-03）：响度归一化。
    $ebuPlan = $planner->plan($w38Loader->loadString($w38Base . "#audio.loudness ebu\n", 'w38ebu'), $context);
    $ebuArgv = $ebuPlan->processes[0]->argv;
    $afAt = array_search('-af', $ebuArgv, true);
    $afValue = $afAt === false ? '' : (string)$ebuArgv[$afAt + 1];
    check(str_contains($afValue, 'loudnorm=I=-23'), 'w38 ebu loudnorm filter', $afValue);
    $baAt = array_search('-b:a', $ebuArgv, true);
    check($baAt !== false && (string)$ebuArgv[$baAt + 1] === '64k', 'w38 loudness keeps audio bitrate');

    $dialnormError = '';
    try {
        $planner->plan($w38Loader->loadString($w38Base . "#audio.loudness dialnorm\n", 'w38dn1'), $context);
    } catch (\Throwable $e) {
        $dialnormError = $e->getMessage();
    }
    check(str_contains($dialnormError, 'dialnorm'), 'w38 dialnorm rejected for aac', $dialnormError);

    // AC3 编码器下 dialnorm 走编码器选项。
    $ac3Dir = $tmp . '/w38params/ac3';
    @mkdir($ac3Dir, 0700, true);
    file_put_contents($ac3Dir . '/v1.json', (string)json_encode([
        'name' => 'ac3', 'version' => 1,
        'video' => ['codec' => 'libx264', 'preset' => 'veryfast', 'bitrate' => '800k', 'resolution' => '640x360', 'fps' => 25, 'pixFmt' => 'yuv420p'],
        'audio' => ['codec' => 'ac3', 'bitrate' => '128k', 'samplerate' => 48000, 'channels' => 2],
        'filters' => [], 'hwaccel' => ['mode' => 'off', 'vendor' => 'none'],
    ]));
    $ac3Context = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $tmp . '/w38params', 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $ac3Raw = str_replace('h264-360', 'ac3', $w38Base) . "#audio.loudness dialnorm\n";
    $ac3Plan = $planner->plan($w38Loader->loadString($ac3Raw, 'w38dn2'), $ac3Context);
    $ac3Argv = $ac3Plan->processes[0]->argv;
    $dnAt = array_search('-dialnorm', $ac3Argv, true);
    check($dnAt !== false && (string)$ac3Argv[$dnAt + 1] === '-23', 'w38 dialnorm encoder option for ac3');

    // W38（T6-03）：multi-pass —— 文件型输出两遍，直播输出拒绝。
    $mpBase = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#inputs.0.test.timecode false\n#encode.multiPass on\n#outputs.0.name file\n#outputs.0.type file\n"
        . "#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w38-out.mp4\n";
    $mpPlan = $planner->plan($w38Loader->loadString($mpBase, 'w38mp'), $context);
    check(count($mpPlan->processes) === 2, 'w38 multi-pass emits two processes', 'count=' . count($mpPlan->processes));
    $mpPass1 = $mpPlan->processes[0];
    $mpMain = $mpPlan->processes[1];
    check($mpPass1->role === 'pass1' && $mpMain->role === 'main', 'w38 multi-pass roles');
    $p1At = array_search('-pass', $mpPass1->argv, true);
    check($p1At !== false && (string)$mpPass1->argv[$p1At + 1] === '1', 'w38 pass1 argv');
    check(in_array('-passlogfile', $mpPass1->argv, true) && in_array('-f', $mpPass1->argv, true) && in_array('null', $mpPass1->argv, true), 'w38 pass1 writes null output');
    $p2At = array_search('-pass', $mpMain->argv, true);
    check($p2At !== false && (string)$mpMain->argv[$p2At + 1] === '2', 'w38 pass2 argv');
    check($mpMain->dependsOn === ['pass1'], 'w38 pass2 depends on pass1');
    check(str_contains((string)($mpMain->labels['passlog'] ?? ''), '/passlog/'), 'w38 passlog under var tmp');
    check(str_contains((string)($mpMain->labels['passlog'] ?? ''), 'w38mp'), 'w38 passlog named per channel');

    $mpLiveError = '';
    try {
        $planner->plan($w38Loader->loadString($w38Base . "#encode.multiPass on\n", 'w38mp2'), $context);
    } catch (\Throwable $e) {
        $mpLiveError = $e->getMessage();
    }
    check(str_contains($mpLiveError, 'multiPass'), 'w38 multi-pass rejected for live output', $mpLiveError);

    // W47（T6-04）：缩略图/雪碧图 BATCH 与源预检 ffprobe —— 默认关闭不改计划。
    $w47Base = "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/live/w47\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
        . "#outputs.0.path {$tmp}/w47-hls\n#outputs.0.segment 2\n#outputs.0.list 4\n";
    $w47PlanDefault = $planner->plan($w38Loader->loadString($w47Base, 'w47def'), $context);
    $w47Roles = array_map(static fn ($p): string => (string)$p->role, $w47PlanDefault->processes);
    check($w47Roles === ['main'], 'w47 default plan has no batch processes', implode(',', $w47Roles));
    check(
        !str_contains(implode(' ', $w47PlanDefault->processes[0]->argv), '-frames:v'),
        'w47 default main argv unchanged'
    );

    $w47ThumbPlan = $planner->plan($w38Loader->loadString($w47Base . "#thumbnail.enabled true\n#thumbnail.count 6\n", 'w47thumb'), $context);
    $w47ThumbRoles = array_map(static fn ($p): string => (string)$p->role, $w47ThumbPlan->processes);
    check($w47ThumbRoles === ['main', 'thumbnail'], 'w47 thumbnail adds batch process', implode(',', $w47ThumbRoles));
    $w47Thumb = $w47ThumbPlan->processes[1];
    check(($w47Thumb->labels['batch'] ?? '') === '1' && $w47Thumb->dependsOn === ['main'], 'w47 thumbnail is batch on main');
    $w47ThumbArgv = implode(' ', $w47Thumb->argv);
    check(
        str_contains($w47ThumbArgv, '-frames:v 6') && str_contains($w47ThumbArgv, 'image2')
            && str_contains($w47ThumbArgv, $tmp . '/w47-hls/preview/'),
        'w47 thumbnail argv exports frames to preview dir',
        $w47ThumbArgv
    );

    $w47SpritePlan = $planner->plan(
        $w38Loader->loadString($w47Base . "#thumbnail.enabled true\n#sprite.enabled true\n#sprite.cols 3\n#sprite.rows 2\n#sprite.tile 160x90\n#sprite.interval 30s\n", 'w47sprite'),
        $context
    );
    $w47Sprite = null;
    foreach ($w47SpritePlan->processes as $w47p) {
        if ($w47p->role === 'sprite') {
            $w47Sprite = $w47p;
        }
    }
    check($w47Sprite !== null, 'w47 sprite adds batch process');
    if ($w47Sprite !== null) {
        check(($w47Sprite->labels['batch'] ?? '') === '1' && $w47Sprite->dependsOn === ['thumbnail'], 'w47 sprite batch after thumbnail');
        check(($w47Sprite->labels['afterBatch'] ?? '') === 'thumbnail', 'w47 sprite uses afterBatch gating');
        check(
            str_contains((string)($w47Sprite->labels['spriteDescriptor'] ?? ''), 'sprite.json')
                && str_contains((string)($w47Sprite->labels['spriteImage'] ?? ''), 'sprite.jpg'),
            'w47 sprite labels carry artifact paths'
        );
        $w47SpriteArgv = implode(' ', $w47Sprite->argv);
        check(
            str_contains($w47SpriteArgv, 'tva-sprite') && str_contains($w47SpriteArgv, '--cols 3')
                && str_contains($w47SpriteArgv, '--rows 2') && str_contains($w47SpriteArgv, '--interval 30'),
            'w47 sprite argv parameterized',
            $w47SpriteArgv
        );
    }

    $w47SpriteOnly = $planner->plan($w38Loader->loadString($w47Base . "#sprite.enabled true\n", 'w47s2'), $context);
    $w47SpriteOnlyRoles = array_map(static fn ($p): string => (string)$p->role, $w47SpriteOnly->processes);
    check($w47SpriteOnlyRoles === ['main'], 'w47 sprite without frames does not spawn');
    $w47SpriteWarn = array_values(array_filter(
        (array)($w47SpriteOnly->meta['warnings'] ?? []),
        static fn ($w): bool => is_array($w) && ($w['code'] ?? '') === 'sprite.no_frames'
    ));
    check($w47SpriteWarn !== [], 'w47 sprite warns when no frame source');

    // W49：雪碧图「图上第 N 格 = 描述文件第 N 帧」。
    // 旧实现用 glob 直接读整个 preview 目录：选的是最新 N 张，ffmpeg 却从最早读；
    // 损坏帧还会被 mjpeg 静默跳过（ffmpeg 仍返回 0），图与描述必然错位。
    // 这里用 6 张红（早）+ 6 张蓝（晚）+ 1 张损坏帧 + 非图片 + 上一轮 sprite.jpg 验证。
    if (DIRECTORY_SEPARATOR === '/') {
        $w49Dir = $tmp . '/w49-sprite';
        @mkdir($w49Dir, 0700, true);
        $w49Groups = [
            ['red', ['20261213000000', '20261213000010', '20261213000020', '20261213000030', '20261213000040', '20261213000050']],
            ['blue', ['20261213010000', '20261213010010', '20261213010020', '20261213010030', '20261213010040', '20261213010050']],
        ];
        $w49Made = true;
        foreach ($w49Groups as [$w49Color, $w49Stamps]) {
            foreach ($w49Stamps as $w49Stamp) {
                @exec(
                    '/usr/bin/ffmpeg -hide_banner -loglevel error -y -f lavfi -i '
                    . escapeshellarg('color=c=' . $w49Color . ':s=320x180') . ' -frames:v 1 '
                    . escapeshellarg($w49Dir . '/' . $w49Stamp . '.jpg') . ' 2>/dev/null',
                    $w49ExecOut,
                    $w49ExecRc
                );
                if ($w49ExecRc !== 0) {
                    $w49Made = false;
                }
            }
        }
        file_put_contents($w49Dir . '/notes.txt', 'not an image');
        file_put_contents($w49Dir . '/20261213020000.jpg', random_bytes(64)); // 时间戳最新的损坏帧
        if ($w49Made) {
            copy($w49Dir . '/20261213000000.jpg', $w49Dir . '/sprite.jpg');   // 上一轮产物
        }
        $w49Php = phpCliBinary();
        $w49Bin = preg_match('/^php(\d+(\.\d+)*)?(\.exe)?$/', strtolower(basename($w49Php))) === 1
            ? [$w49Php]
            : [$w49Php, 'php-cli'];
        $w49Script = $root . '/bin/tva-sprite';
        $w49RunSprite = static function (string $dir) use ($w49Bin, $w49Script): array {
            $desc = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = @proc_open(
                array_merge($w49Bin, [$w49Script, '--dir', $dir, '--cols', '3', '--rows', '2', '--tile', '160x90',
                    '--interval', '30', '--out', $dir . '/sprite.jpg', '--json', $dir . '/sprite.json',
                    '--ffmpeg', '/usr/bin/ffmpeg']),
                $desc,
                $pipes
            );
            if (!is_resource($proc)) {
                return [255, '', 'cannot spawn', null];
            }
            $out = (string)stream_get_contents($pipes[1]);
            $err = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            $json = is_file($dir . '/sprite.json')
                ? json_decode((string)file_get_contents($dir . '/sprite.json'), true)
                : null;
            return [$code, $out, $err, $json];
        };
        if (!$w49Made) {
            check(true, 'w49 sprite frame alignment (ffmpeg 不可用，跳过)');
        } else {
            [$w49Code, , $w49Err, $w49Json] = $w49RunSprite($w49Dir);
            check($w49Code === 0 && is_array($w49Json), 'w49 sprite generated', trim($w49Err));
            if (is_array($w49Json)) {
                $w49Frames = (array)($w49Json['frames'] ?? []);
                check(count($w49Frames) === 6, 'w49 sprite keeps exactly the newest grid', 'frames=' . count($w49Frames));
                check((int)($w49Json['sprite']['frames'] ?? 0) === 6, 'w49 descriptor frame count matches');
                $w49First = (string)($w49Frames[0]['file'] ?? '');
                check(str_starts_with($w49First, '2026121301'), 'w49 first frame is from newest group', $w49First);
                check(
                    !str_starts_with($w49First, 'sprite'),
                    'w49 previous sprite output excluded from frames',
                    $w49First
                );
                $w49Times = array_map(static fn ($f): int => (int)($f['time'] ?? -1), $w49Frames);
                check($w49Times === [0, 10, 20, 30, 40, 50], 'w49 frame times from filename', implode(',', $w49Times));
                check((string)($w49Json['sprite']['time_source'] ?? '') === 'filename', 'w49 descriptor marks filename time source');
                check(
                    in_array('20261213020000.jpg', (array)($w49Json['sprite']['skipped'] ?? []), true),
                    'w49 corrupt frame skipped and recorded',
                    (string)json_encode($w49Json['sprite']['skipped'] ?? [])
                );
                $w49Dims = trim((string)@shell_exec(
                    '/usr/bin/ffprobe -v error -select_streams v:0 -show_entries stream=width,height -of csv=p=0 '
                    . escapeshellarg($w49Dir . '/sprite.jpg') . ' 2>/dev/null'
                ));
                check($w49Dims === '480,180', 'w49 sprite dimensions match grid', $w49Dims);
                $w49PxFile = $w49Dir . '/px.rgb';
                @exec(
                    '/usr/bin/ffmpeg -hide_banner -loglevel error -y -i ' . escapeshellarg($w49Dir . '/sprite.jpg')
                    . ' -vf ' . escapeshellarg('format=rgb24,crop=2:2:2:2,scale=1:1') . ' -f rawvideo '
                    . escapeshellarg($w49PxFile) . ' 2>/dev/null'
                );
                $w49Px = is_file($w49PxFile) ? (string)file_get_contents($w49PxFile) : '';
                $w49R = strlen($w49Px) >= 3 ? ord($w49Px[0]) : -1;
                $w49B = strlen($w49Px) >= 3 ? ord($w49Px[2]) : -1;
                check(
                    $w49R >= 0 && $w49B > 180 && $w49R < 80,
                    'w49 first tile pixels belong to newest group',
                    "r={$w49R} b={$w49B}"
                );
            }
            // 只有 3 张图：照样生成，frames=3。
            $w49Three = $tmp . '/w49-sprite3';
            @mkdir($w49Three, 0700, true);
            foreach (['20261213010030', '20261213010040', '20261213010050'] as $w49Stamp3) {
                copy($w49Dir . '/' . $w49Stamp3 . '.jpg', $w49Three . '/' . $w49Stamp3 . '.jpg');
            }
            [$w49Code3, , $w49Err3, $w49Json3] = $w49RunSprite($w49Three);
            check($w49Code3 === 0 && is_array($w49Json3), 'w49 sprite works with three frames', trim($w49Err3));
            if (is_array($w49Json3)) {
                check((int)($w49Json3['sprite']['frames'] ?? 0) === 3, 'w49 three-frame descriptor count');
                check(
                    (string)($w49Json3['frames'][2]['file'] ?? '') === '20261213010050.jpg',
                    'w49 three-frame order preserved',
                    (string)($w49Json3['frames'][2]['file'] ?? '')
                );
            }
        }
    }

    // W50（T6-02）：按需转码 —— 配置键、空闲判定、播放活动来源、IDLE 状态与详情 payload。
    $w50Base = "#type transcode\n#enabled true\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w50-hls\n";
    $w50On = $loader->loadString($w50Base . "#lifecycle.onDemand on\n#lifecycle.idleTimeout 30s\n", 'w50on');
    check(\Streaming\Kernel\Lifecycle::onDemand($w50On) === true, 'w50 on-demand on parsed');
    check(\Streaming\Kernel\Lifecycle::idleTimeoutSeconds($w50On) === 30, 'w50 idle timeout 30s');
    $w50Off = $loader->loadString($w50Base, 'w50off');
    check(\Streaming\Kernel\Lifecycle::onDemand($w50Off) === false, 'w50 on-demand off by default');
    check(\Streaming\Kernel\Lifecycle::idleTimeoutSeconds($w50Off) === 300, 'w50 idle timeout default 5m');
    check(
        \Streaming\Kernel\Lifecycle::normalizeTimeout('10m') === 600
            && \Streaming\Kernel\Lifecycle::normalizeTimeout('bad') === 300,
        'w50 duration parser and fallback'
    );
    $w50Active = \Streaming\Kernel\Lifecycle::decide(1000, 0, 300, 1100);
    check(
        $w50Active['active'] === true && $w50Active['remaining'] === 200,
        'w50 request keeps channel active',
        (string)json_encode($w50Active)
    );
    $w50Warm = \Streaming\Kernel\Lifecycle::decide(0, 1000, 60, 1010);
    check($w50Warm['active'] === true && $w50Warm['reason'] === 'warmup', 'w50 warmup window keeps fresh start');
    $w50Idle = \Streaming\Kernel\Lifecycle::decide(1000, 0, 60, 1061);
    check($w50Idle['active'] === false, 'w50 no request past timeout is idle');
    $w50Never = \Streaming\Kernel\Lifecycle::decide(0, 0, 60, 1000);
    check(
        $w50Never['active'] === false && $w50Never['reason'] === 'no_request',
        'w50 never-requested channel is idle'
    );
    $w50Schema = \Streaming\Plugin\Transcode\Schema::build();
    check(
        $w50Schema->field('lifecycle.onDemand') !== null && $w50Schema->field('lifecycle.idleTimeout') !== null,
        'w50 schema exposes lifecycle keys'
    );
    $w50SchemaFields = array_column(
        $w50Schema->validate(['type' => 'transcode', 'lifecycle' => ['onDemand' => 'maybe', 'idleTimeout' => 'soon']]),
        'field'
    );
    check(
        in_array('lifecycle.onDemand', $w50SchemaFields, true) && in_array('lifecycle.idleTimeout', $w50SchemaFields, true),
        'w50 invalid lifecycle values rejected',
        implode(',', $w50SchemaFields)
    );
    // 关闭时计划/进程完全不变。
    $w50PlanOff = $planner->plan(
        $loader->loadString($w50Base . "#lifecycle.onDemand off\n#lifecycle.idleTimeout 30s\n", 'w50plan'),
        $context
    );
    $w50PlanNone = $planner->plan($loader->loadString($w50Base, 'w50plan'), $context);
    check(
        json_encode($w50PlanOff->processes) === json_encode($w50PlanNone->processes),
        'w50 off keeps plan processes unchanged'
    );
    // 空闲状态在列表/详情里的文案与 payload。
    check(\Streaming\Http\View::stateLabel('IDLE') === '空闲', 'w50 idle state label');
    check(str_contains(\Streaming\Http\View::statePill('IDLE'), '空闲'), 'w50 idle state pill');
    check(str_contains(\Streaming\Http\View::comboInfo('on', 'IDLE')['text'], '按需'), 'w50 idle combo text');
    $w50Payload = \Streaming\Http\HttpKernel::lifecycleStateFor(
        ['observed_state' => 'IDLE', 'last_activity_at' => 1000, 'idle_since' => 1200],
        true,
        60,
        1010
    );
    check(
        $w50Payload['on_demand'] === true && $w50Payload['idle_remaining'] === 50 && $w50Payload['state'] === 'IDLE',
        'w50 lifecycle payload reports remaining idle',
        (string)json_encode($w50Payload)
    );

    // 播放活动来源：站点访问日志新增行 → 频道活动时间；半行/非 JSON 不误判。
    $w50LogStore = StateStore::open($tmp . '/w50-access.sqlite');
    $w50LogStore->upsertChannel('acc', 'transcode', 'd', true, 'accid123');
    $w50Log = $tmp . '/w50-access.log';
    file_put_contents($w50Log, json_encode(['request' => ['uri' => '/live/accid123/playlist.m3u8']]) . "\n");
    $w50Watcher = new \Streaming\Kernel\ActivityWatcher($w50Log);
    $w50First = $w50Watcher->poll($w50LogStore);
    check(($w50First['touched'] ?? []) === [], 'w50 watcher skips history at startup');
    file_put_contents(
        $w50Log,
        json_encode(['request' => ['uri' => '/live/accid123/playlist.m3u8?token=x']]) . "\n"
        . json_encode(['request' => ['uri' => '/admin']]) . "\n",
        FILE_APPEND
    );
    $w50Poll = $w50Watcher->poll($w50LogStore);
    $w50Row = $w50LogStore->getChannel('acc');
    check(
        isset($w50Poll['touched']['acc']) && (int)($w50Row['last_activity_at'] ?? 0) > 0,
        'w50 watcher touches channel on playlist request'
    );
    file_put_contents($w50Log, '{"request":{"uri":"/live/accid123/seg.ts"}}', FILE_APPEND); // 无换行 = 半行
    $w50Partial = $w50Watcher->poll($w50LogStore);
    check(($w50Partial['touched'] ?? []) === [], 'w50 watcher waits for complete line');
    file_put_contents($w50Log, "\n", FILE_APPEND);
    $w50Full = $w50Watcher->poll($w50LogStore);
    check(isset($w50Full['touched']['acc']), 'w50 watcher consumes completed line');
    file_put_contents($w50Log, "garbage\n", FILE_APPEND);
    $w50Garbage = $w50Watcher->poll($w50LogStore);
    check(($w50Garbage['skipped'] ?? 0) >= 1, 'w50 watcher ignores non-json lines');
    // 只对待按需频道记活动：常驻频道不应因为播放请求被写入活动列。
    $w50LogStore->upsertChannel('acc2', 'transcode', 'd', true, 'accid2');
    file_put_contents($w50Log, json_encode(['request' => ['uri' => '/live/accid2/playlist.m3u8']]) . "\n", FILE_APPEND);
    $w50Filtered = $w50Watcher->poll($w50LogStore, null, ['acc']);
    check(
        ($w50Filtered['touched'] ?? []) === [] && (int)($w50LogStore->getChannel('acc2')['last_activity_at'] ?? 0) === 0,
        'w50 watcher skips non on-demand channels'
    );
    file_put_contents($w50Log, json_encode(['request' => ['uri' => '/live/accid2/playlist.m3u8']]) . "\n", FILE_APPEND);
    $w50Filtered2 = $w50Watcher->poll($w50LogStore, null, ['acc2']);
    check(isset($w50Filtered2['touched']['acc2']), 'w50 watcher touches on-demand channel');
    $w50LogStore->setIdle('acc', 1234);
    check((string)($w50LogStore->getChannel('acc')['observed_state'] ?? '') === 'IDLE', 'w50 set idle marks state');
    $w50LogStore->touchActivity('acc', 2000);
    check(($w50LogStore->getChannel('acc')['idle_since'] ?? null) === null, 'w50 activity clears idle marker');
    $w50Before = (int)($w50LogStore->getChannel('acc')['last_activity_at'] ?? 0);
    $w50LogStore->touchActivity('acc', 1500);
    check(
        (int)($w50LogStore->getChannel('acc')['last_activity_at'] ?? 0) === $w50Before,
        'w50 activity time never goes backwards'
    );

    // 引擎级：无请求不拉起 → 请求拉起 → 预热不误停 → 超时停到 IDLE 且不熔断 → 再请求再拉起。
    if (DIRECTORY_SEPARATOR === '/') {
        $w50Root = $tmp . '/w50root';
        foreach (['/config/tvlist', '/config/encoding-params/h264-360', '/var/state', '/var/log', '/var/media', '/var/run'] as $w50Dir) {
            @mkdir($w50Root . $w50Dir, 0700, true);
        }
        copy($root . '/config/plugins.php', $w50Root . '/config/plugins.php');
        foreach (glob($root . '/config/encoding-params/h264-360/*') ?: [] as $w50Src) {
            copy($w50Src, $w50Root . '/config/encoding-params/h264-360/' . basename($w50Src));
        }
        $w50Fake = $w50Root . '/fake-ffmpeg';
        file_put_contents($w50Fake, "#!/bin/sh\nsleep 60\n");
        chmod($w50Fake, 0755);
        file_put_contents(
            $w50Root . '/config/tvlist/w50.tvlist',
            "#type transcode\n#enabled true\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
            . "#outputs.0.path {$w50Root}/var/media/w50\n#outputs.0.segment 2\n#outputs.0.list 4\n"
            . "#lifecycle.onDemand on\n#lifecycle.idleTimeout 60s\n"
        );
        $w50Store = StateStore::open($w50Root . '/var/state/transcoder.sqlite');
        $w50Sup = new Supervisor($w50Store, new ProcessBackend($w50Root . '/var/log', $w50Root . '/var/media'));
        $w50Ctx = new \Streaming\Contract\RuntimeContext(
            root: $w50Root,
            paths: [
                'config' => $w50Root . '/config',
                'encoding_params' => $w50Root . '/config/encoding-params',
                'tvlist' => $w50Root . '/config/tvlist',
                'media' => $w50Root . '/var/media',
                'logs' => $w50Root . '/var/log',
            ],
            ffmpeg: $w50Fake,
            ffprobe: $w50Fake,
            capabilities: null,
        );
        $w50Engine = new \Streaming\Kernel\ReconcileEngine(
            $w50Store,
            new ConfigLoader(),
            $planner,
            new \Streaming\Kernel\PreflightRunner(),
            $w50Sup,
            $w50Ctx,
            $w50Root . '/config/tvlist',
            true
        );
        $w50Run = $w50Engine->reconcileOnce(3);
        $w50Chan = $w50Store->getChannel('w50');
        check(
            (string)($w50Chan['observed_state'] ?? '') === 'IDLE',
            'w50 on-demand starts idle',
            (string)($w50Chan['observed_state'] ?? '?')
        );
        check($w50Store->listTasks('w50') === [], 'w50 idle spawns no task');
        check((string)($w50Run['channels'][0]['observed'] ?? '') === 'IDLE', 'w50 reconcile summary reports idle');
        check($w50Engine->onDemandChannels() === ['w50'], 'w50 engine lists on-demand channels');

        $w50Store->touchActivity('w50');
        $w50Run = $w50Engine->reconcileOnce(3);
        $w50Main = $w50Store->getTask('w50:main');
        check(
            ($w50Main['state'] ?? '') === 'RUNNING' && (int)($w50Main['pid'] ?? 0) > 0,
            'w50 request starts main process',
            (string)($w50Main['state'] ?? '?')
        );
        check(
            in_array('task.on_demand_start', array_column($w50Store->listEvents('w50', 50), 'kind'), true),
            'w50 start event recorded'
        );

        // 预热：活动时间已过期，但任务刚启动 → 不停。
        $w50Store->pdo()->exec('UPDATE channels SET last_activity_at = ' . (time() - 3600) . " WHERE name = 'w50'");
        $w50Engine->reconcileOnce(3);
        $w50Main = $w50Store->getTask('w50:main');
        check(($w50Main['state'] ?? '') === 'RUNNING', 'w50 warmup keeps freshly started task');

        // 预热结束且无请求 → 停到 IDLE，不进退避、不写熔断事件。
        $w50Store->pdo()->exec("UPDATE task_runs SET started_at = started_at - 120 WHERE task_id = 'w50:main'");
        $w50Engine->reconcileOnce(3);
        $w50Main = $w50Store->getTask('w50:main');
        $w50EventKinds = array_column($w50Store->listEvents('w50', 100), 'kind');
        check(($w50Main['state'] ?? '') === 'IDLE', 'w50 idle stop marks task IDLE', (string)($w50Main['state'] ?? '?'));
        check(
            (string)($w50Store->getChannel('w50')['observed_state'] ?? '') === 'IDLE',
            'w50 idle stop marks channel IDLE'
        );
        check(in_array('task.idle_stop', $w50EventKinds, true), 'w50 idle stop event recorded');
        check(!in_array('task.backoff', $w50EventKinds, true), 'w50 idle stop does not back off');
        check(!in_array('task.quarantined', $w50EventKinds, true), 'w50 idle stop does not open circuit');
        check((int)($w50Main['attempts'] ?? -1) === 0, 'w50 idle stop resets attempts');

        // 再次请求 → 重新拉起，并再记一次唤醒事件。
        $w50Store->touchActivity('w50');
        $w50Engine->reconcileOnce(3);
        $w50Main = $w50Store->getTask('w50:main');
        check(
            ($w50Main['state'] ?? '') === 'RUNNING' && (int)($w50Main['pid'] ?? 0) > 0,
            'w50 second request restarts main',
            (string)($w50Main['state'] ?? '?')
        );
        $w50Wakes = array_values(array_filter(
            $w50Store->listEvents('w50', 100),
            static fn ($e): bool => is_array($e) && ($e['kind'] ?? '') === 'task.on_demand_start'
        ));
        check(count($w50Wakes) >= 2, 'w50 wake event recorded again', 'count=' . count($w50Wakes));

        // 与定期重启共存：到点重启后仍 RUNNING（不会被误判空闲）。
        $w50Store->touchActivity('w50');
        $w50Store->updateTask('w50:main', ['next_restart_at' => time() - 1]);
        $w50Engine->reconcileOnce(3);
        $w50Main = $w50Store->getTask('w50:main');
        check(($w50Main['state'] ?? '') === 'RUNNING', 'w50 scheduled restart keeps running');
        check(
            in_array('restart.scheduled', array_column($w50Store->listEvents('w50', 100), 'kind'), true),
            'w50 scheduled restart still fires'
        );
        $w50Sup->stopChannel('w50');
    }

    // 源预检：真实文件 → ok；不可达地址 → 失败但默认不阻断；strictInput 才阻断。
    if (DIRECTORY_SEPARATOR === '/') {        $w47Sample = $tmp . '/w47-input.ts';
        @exec('/usr/bin/ffmpeg -hide_banner -loglevel error -f lavfi -i testsrc2=size=160x90:rate=10 -t 2 '
            . '-c:v libx264 -preset ultrafast -f mpegts ' . escapeshellarg($w47Sample) . ' 2>/dev/null');
        $w47Runner = new \Streaming\Kernel\PreflightRunner();
        if (is_file($w47Sample) && filesize($w47Sample) > 0) {
            $probeOk = $w47Runner->probeInput('/usr/bin/ffprobe', $w47Sample, 4);
            check(
                $probeOk['ok'] === true && $probeOk['video'] !== '' && $probeOk['width'] === 160,
                'w47 input probe parses real file',
                (string)json_encode($probeOk, JSON_UNESCAPED_UNICODE)
            );
        } else {
            check(true, 'w47 input probe parses real file (ffmpeg 不可用，跳过)');
        }
        $probeBad = $w47Runner->probeInput('/usr/bin/ffprobe', 'udp://127.0.0.1:5998', 3);
        check($probeBad['ok'] === false && $probeBad['error'] !== '', 'w47 input probe reports unreachable input', (string)$probeBad['error']);

        $w47ProbeCtx = new \Streaming\Contract\RuntimeContext(
            root: $root,
            paths: ['config' => $root . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist'],
            ffmpeg: '/usr/bin/ffmpeg',
            ffprobe: '/usr/bin/ffprobe',
            capabilities: null,
        );
        $w47FailBase = str_replace('rtsp://127.0.0.1/live/w47', 'udp://127.0.0.1:5998', $w47Base);
        $w47SoftPlan = $planner->plan(
            $w38Loader->loadString($w47FailBase . "#preflight.input true\n#preflight.timeout 3\n", 'w47soft'),
            $w47ProbeCtx
        );
        check(($w47SoftPlan->meta['input_probe']['ok'] ?? true) === false, 'w47 probe failure recorded in meta');
        check(count($w47SoftPlan->processes) >= 1, 'w47 probe failure does not block plan');
        $w47StrictError = '';
        try {
            $planner->plan(
                $w38Loader->loadString($w47FailBase . "#preflight.input true\n#preflight.strictInput true\n#preflight.timeout 3\n", 'w47strict'),
                $w47ProbeCtx
            );
        } catch (\Throwable $e) {
            $w47StrictError = $e->getMessage();
        }
        check(str_contains($w47StrictError, 'strictInput'), 'w47 strictInput blocks on probe failure', $w47StrictError);
    }

    // 批处理生命周期：成功→EXITED_OK；失败→BACKOFF；两者都不影响频道状态。
    if (DIRECTORY_SEPARATOR === '/') {
        $w47BatchStore = StateStore::open($tmp . '/w47-batch.sqlite');
        $w47BatchSup = new Supervisor($w47BatchStore, $backend);
        $w47BatchStore->upsertChannel('bt', 'transcode', 'digest', true);
        $w47BatchConfig = new ChannelConfig('bt', 'transcode', '', '', [], 'digest');
        $w47Main = new ProcessSpec(
            role: 'main',
            binary: '/bin/sh',
            argv: ['/bin/sh', '-c', 'sleep 30'],
            labels: ['restartInterval' => 'off']
        );
        $w47BatchOk = new ProcessSpec(
            role: 'thumbnail',
            binary: '/bin/sh',
            argv: ['/bin/sh', '-c', 'exit 0'],
            dependsOn: ['main'],
            labels: ['batch' => '1', 'outputKind' => '']
        );
        $w47BatchPlan = new TaskPlan('service', [$w47Main, $w47BatchOk]);
        $w47Budget = 3;
        $w47BatchResult = $w47BatchSup->reconcileChannel($w47BatchStore->getChannel('bt'), $w47BatchConfig, $w47BatchPlan, $w47Budget);
        sleep(1);
        $w47Budget = 3;
        $w47BatchResult = $w47BatchSup->reconcileChannel($w47BatchStore->getChannel('bt'), $w47BatchConfig, $w47BatchPlan, $w47Budget);
        $w47ThumbTask = $w47BatchStore->getTask('bt:thumbnail');
        check(($w47ThumbTask['state'] ?? '') === 'EXITED_OK', 'w47 batch task exits ok', (string)($w47ThumbTask['state'] ?? '?'));
        check((int)($w47ThumbTask['batch'] ?? 0) === 1, 'w47 batch flag persisted');
        check((string)($w47BatchResult['status'] ?? '') === 'RUNNING', 'w47 batch success keeps channel status', (string)($w47BatchResult['status'] ?? '?'));
        $w47BatchSup->stopChannel('bt');

        // 失败场景：批处理 exit 1，频道仍应保持 main 的 RUNNING。
        $w47FailStore = StateStore::open($tmp . '/w47-batch-fail.sqlite');
        $w47FailSup = new Supervisor($w47FailStore, $backend);
        $w47FailStore->upsertChannel('btf', 'transcode', 'digest', true);
        $w47FailConfig = new ChannelConfig('btf', 'transcode', '', '', [], 'digest');
        $w47FailMain = new ProcessSpec(role: 'main', binary: '/bin/sh', argv: ['/bin/sh', '-c', 'sleep 30'], labels: ['restartInterval' => 'off']);
        $w47FailBatch = new ProcessSpec(
            role: 'sprite',
            binary: '/bin/sh',
            argv: ['/bin/sh', '-c', 'exit 1'],
            dependsOn: ['main'],
            labels: ['batch' => '1', 'outputKind' => '']
        );
        $w47FailPlan = new TaskPlan('service', [$w47FailMain, $w47FailBatch]);
        $w47Budget = 3;
        $w47FailSup->reconcileChannel($w47FailStore->getChannel('btf'), $w47FailConfig, $w47FailPlan, $w47Budget);
        usleep(600000);
        $w47Budget = 3;
        $w47FailResult = $w47FailSup->reconcileChannel($w47FailStore->getChannel('btf'), $w47FailConfig, $w47FailPlan, $w47Budget);
        $w47FailTask = $w47FailStore->getTask('btf:sprite');
        check(in_array((string)($w47FailTask['state'] ?? ''), ['BACKOFF', 'QUARANTINED'], true), 'w47 batch failure backs off', (string)($w47FailTask['state'] ?? '?'));
        check((string)($w47FailResult['status'] ?? '') === 'RUNNING', 'w47 batch failure keeps channel running', (string)($w47FailResult['status'] ?? '?'));
        $w47FailEvents = array_column($w47FailStore->listEvents('btf', 50), 'kind');
        check(!in_array('stream.stalled', $w47FailEvents, true), 'w47 batch failure does not mark degraded');
        $w47FailSup->stopChannel('btf');
    }





    // T4-43 HTTP 层集成测试：真实请求接口/页面，断言响应可解析且不含 PHP 警告。
    // 之前只测内部方法，漏掉了「servicesData 缺 status 字段 → 警告写进响应体」这类运行时错误。
    $httpRoot = $tmp . '/http';
    foreach (['/config/tvlist', '/config/encoding-params', '/var/state', '/var/log', '/var/media', '/var/run'] as $dir) {
        @mkdir($httpRoot . $dir, 0700, true);
    }
    copy($root . '/config/plugins.php', $httpRoot . '/config/plugins.php');
    // 写操作会做 plan 预检，需要真实编码参数目录（复制而不是链接，避免污染仓库文件）。
    foreach (['h264-360', 'h264-720'] as $profileName) {
        foreach (array_merge([$root . '/config/encoding-params/' . $profileName], glob($root . '/config/encoding-params/' . $profileName . '/*') ?: []) as $srcPath) {
            if (is_file($srcPath)) {
                @mkdir($httpRoot . '/config/encoding-params/' . $profileName, 0700, true);
                copy($srcPath, $httpRoot . '/config/encoding-params/' . $profileName . '/' . basename($srcPath));
            }
        }
    }
    file_put_contents(
        $httpRoot . '/config/tvlist/demo.tvlist',
        "#type transcode\n#inputs.0.url rtmp://127.0.0.1/live/demo\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
        . "#outputs.0.path " . $httpRoot . "/var/media/hls\n#outputs.0.segment 2\n"
        . "#outputs.1.name rtmp\n#outputs.1.type rtmp\n#outputs.1.url rtmp://127.0.0.1/live/out\n"
    );
    $publishFile = $httpRoot . '/config/publish.json';
    file_put_contents($publishFile, (string)json_encode([
        'entries' => [
            ['id' => 'pub-file', 'channel' => 'demo', 'output' => 'file', 'kind' => 'FILE', 'mode' => 'frampp-subpath', 'url' => '/files/demo.mp4', 'target' => $httpRoot . '/var/media/missing.mp4', 'access' => 'intranet'],
            ['id' => 'pub-idle', 'channel' => 'demo', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'none', 'url' => '', 'access' => 'intranet'],
        ],
        'updated_at' => time(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    (new \Streaming\Http\AdminUserStore($httpRoot . '/var/state/admin-user.json'))->init('admin', 'test-pass-123');

    $httpBase = '';
    $ready = false;
    // 控制面 stub 只在 Linux 起：Windows 下跨进程 socket 桩不稳定，而 Windows 不是验收环境。
    $controlPort = 0;
    try {
        if (DIRECTORY_SEPARATOR === '/') {
            $controlPort = freePort();
            $controlProc = startControlStub($httpRoot, $controlPort, $httpRoot . '/var/log/control.log');
            // 等控制面 stub 真正监听后再起 HTTP 服务，避免首个写请求拿到 503。
            $controlReady = false;
            for ($i = 0; $i < 100; $i++) {
                $probe = @stream_socket_client('tcp://127.0.0.1:' . $controlPort, $errno, $errstr, 0.2);
                if (is_resource($probe)) {
                    fclose($probe);
                    $controlReady = true;
                    break;
                }
                if ((proc_get_status($controlProc)['running'] ?? false) === false) {
                    break;
                }
                usleep(100000);
            }
            check($controlReady, 't431 control stub ready', (string)@file_get_contents($httpRoot . '/var/log/control.log'));
        } else {
            check(true, 't431 control stub ready (linux only)');
        }
        [$httpProc, $httpPort] = startHttpServer(
            $httpRoot,
            $root . '/tests/http_router.php',
            $httpRoot . '/var/log/http.log',
            $controlPort > 0 ? ['TVA_TEST_CONTROL_PORT' => (string)$controlPort] : []
        );
        $httpBase = 'http://127.0.0.1:' . $httpPort;
        $serverDied = false;
        for ($i = 0; $i < 100; $i++) {
            $ping = httpRequest('GET', $httpBase . '/api/v1/health');
            // 服务起来即可：健康检查在守护进程未运行时按约定返回 503，也说明路由已可用。
            if (in_array($ping['status'], [200, 503], true)) {
                $ready = true;
                break;
            }
            if ((proc_get_status($httpProc)['running'] ?? false) === false) {
                $serverDied = true;
                break;
            }
            usleep(100000);
        }
        check($ready, 't443 http server ready', $serverDied ? '服务进程已退出（见 ' . $httpRoot . '/var/log/http.log）' : '');
    } catch (\Throwable $e) {
        check(false, 't443 http server ready', $e->getMessage());
    }

    if ($ready) {
        $apiHeaders = ['Authorization' => 'Bearer test-token'];

        $pub = httpRequest('GET', $httpBase . '/api/v1/publish', $apiHeaders);
        $pubJson = json_decode($pub['body'], true);
        check($pub['status'] === 200 && is_array($pubJson), 't443 http publish json', substr($pub['body'], 0, 160));
        check(!httpBodyLeaksInternal($pub['body']), 't443 http publish no php warnings', substr($pub['body'], 0, 160));
        $pubData = is_array($pubJson) && is_array($pubJson['data'] ?? null) ? $pubJson['data'] : [];
        check(
            ($pubData['total'] ?? null) === 2 && ($pubData['errors'] ?? null) === 1 && ($pubData['active'] ?? null) === 0,
            't443 http publish stats from probe',
            'total=' . (int)($pubData['total'] ?? -1) . ' errors=' . (int)($pubData['errors'] ?? -1)
        );
        $pubStatuses = array_map(static fn (array $s): string => (string)($s['status'] ?? ''), $pubData['services'] ?? []);
        check($pubStatuses === ['error', 'disabled'], 't443 http publish statuses', implode(',', $pubStatuses));
        check(($pubData['source'] ?? '') === 'publish.json', 't443 http publish source');

        $svc = httpRequest('GET', $httpBase . '/api/v1/services', $apiHeaders);
        $svcJson = json_decode($svc['body'], true);
        $svcData = is_array($svcJson) && is_array($svcJson['data'] ?? null) ? $svcJson['data'] : [];
        check($svc['status'] === 200 && is_array($svcJson), 't443 http services json', substr($svc['body'], 0, 160));
        check(!httpBodyLeaksInternal($svc['body']), 't443 http services no php warnings', substr($svc['body'], 0, 160));
        check(($svcData['total'] ?? null) === 2 && ($svcData['errors'] ?? null) === 1, 't443 http services stats');

        // 删掉 publish.json → 走 tvlist 推导分支（原 warning 就出在这里）。
        // 推导出的 HLS 入口会真实请求本机管理端口；内置服务器单线程，1 条入口约 2s 超时。
        @unlink($publishFile);
        $derived = httpRequest('GET', $httpBase . '/api/v1/publish', $apiHeaders);
        $derivedJson = json_decode($derived['body'], true);
        $derivedData = is_array($derivedJson) && is_array($derivedJson['data'] ?? null) ? $derivedJson['data'] : [];
        check($derived['status'] === 200 && is_array($derivedJson), 't443 http derived json', substr($derived['body'], 0, 160));
        check(!httpBodyLeaksInternal($derived['body']), 't443 http derived no php warnings', substr($derived['body'], 0, 160));
        check(
            ($derivedData['source'] ?? '') === 'derived' && ($derivedData['total'] ?? -1) === 1
                && ($derivedData['errors'] ?? -1) === 0,
            't443 http derived entries unpublished not errors',
            'total=' . (int)($derivedData['total'] ?? -1) . ' errors=' . (int)($derivedData['errors'] ?? -1)
        );
        // W58：推导出来的入口只是“可发布候选”，未写进 publish.json、未下发映射 → 标 未发布，404 不算故障。
        check(
            ($derivedData['services'][0]['status'] ?? '') === 'unpublished'
                && ($derivedData['services'][0]['published'] ?? true) === false,
            't443 http derived entry marked unpublished'
        );

        // 未登录访问管理页：302 到登录页，正文不含 PHP 警告。
        $jar = [];
        $anon = httpRequest('GET', $httpBase . '/admin/services', [], null, $jar);
        check(
            $anon['status'] === 303 && ($anon['headers']['location'] ?? '') === '/admin/signin',
            't443 http admin services redirect',
            'status=' . $anon['status'] . ' location=' . (string)($anon['headers']['location'] ?? '')
        );

        // 登录后访问服务访问页：200、页面正常、无警告。
        $signin = httpRequest('GET', $httpBase . '/admin/signin', [], null, $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $signin['body'], $csrfMatch);
        $csrf = (string)($csrfMatch[1] ?? '');
        $login = httpRequest(
            'POST',
            $httpBase . '/admin/signin',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['_csrf' => $csrf, 'username' => 'admin', 'password' => 'test-pass-123']),
            $jar
        );
        check(
            $login['status'] === 303 && ($login['headers']['location'] ?? '') === '/admin',
            't443 http signin ok',
            'status=' . $login['status'] . ' csrf=' . ($csrf !== '' ? 'yes' : 'no')
        );
        // P0：/admin 根路径必须可达（knownPath 漏 '/' 时这里匿名与登录后都会 404）。
        $anonAdminJar = [];
        $anonAdmin = httpRequest('GET', $httpBase . '/admin', [], null, $anonAdminJar);
        check(
            $anonAdmin['status'] === 303 && ($anonAdmin['headers']['location'] ?? '') === '/admin/signin',
            't443 http admin root redirects when anonymous',
            'status=' . $anonAdmin['status'] . ' location=' . (string)($anonAdmin['headers']['location'] ?? '')
        );
        $adminHome = httpRequest('GET', $httpBase . '/admin', [], null, $jar);
        check(
            $adminHome['status'] === 200 && str_contains($adminHome['body'], '总览'),
            't443 http admin root dashboard',
            'status=' . $adminHome['status']
        );
        check(!httpBodyLeaksInternal($adminHome['body']), 't443 http admin root no php warnings', substr($adminHome['body'], 0, 160));        $channelPage = httpRequest('GET', $httpBase . '/admin/channels/demo', [], null, $jar);
        check(
            $channelPage['status'] === 200 && str_contains($channelPage['body'], 'demo'),
            't443 http channel detail page',
            'status=' . $channelPage['status']
        );
        check(!httpBodyLeaksInternal($channelPage['body']), 't443 http channel detail no php warnings', substr($channelPage['body'], 0, 160));
        $page = httpRequest('GET', $httpBase . '/admin/services', [], null, $jar);
        check($page['status'] === 200 && str_contains($page['body'], '服务访问'), 't443 http admin services page', 'status=' . $page['status']);
        check(!httpBodyLeaksInternal($page['body']), 't443 http admin services no php warnings', substr($page['body'], 0, 160));

        $sysPage = httpRequest('GET', $httpBase . '/admin/system', [], null, $jar);
        check($sysPage['status'] === 200 && str_contains($sysPage['body'], '工具路径'), 't448 http system tools card', 'status=' . $sysPage['status']);
        check(str_contains($sysPage['body'], 'GPU 检测'), 't449 http system gpu card');
        check(str_contains($sysPage['body'], '下载诊断包') && str_contains($sysPage['body'], 'doctor 结果'), 't419 http system diagnostics section');
        check(!httpBodyLeaksInternal($sysPage['body']), 't448 http system no php warnings', substr($sysPage['body'], 0, 160));
        // 1.0.2：社区界面移除插件管理入口/页面；扩展框架保留（插件页面仍由扩展注册）。
        $channelsPage = httpRequest('GET', $httpBase . '/admin/channels', [], null, $jar);
        check(
            $channelsPage['status'] === 200
                && str_contains($channelsPage['body'], '新建频道')
                && !str_contains($channelsPage['body'], 'href="/plugins"')
                && !str_contains($channelsPage['body'], '<span class="nav-label">插件</span>'),
            '1.0.2 plugin UI removed: channels page renders without plugin nav',
            'status=' . $channelsPage['status']
        );
        check(!str_contains($sysPage['body'], 'href="/plugins"'), '1.0.2 system page no plugin nav');
        $pluginsPage = httpRequest('GET', $httpBase . '/admin/plugins', [], null, $jar);
        check($pluginsPage['status'] === 404, '1.0.2 plugin page returns 404', 'status=' . $pluginsPage['status']);
        $pluginsInstall = httpRequest('POST', $httpBase . '/admin/plugins/install', [], '', $jar);
        check($pluginsInstall['status'] === 404, '1.0.2 plugin install route returns 404', 'status=' . $pluginsInstall['status']);
        $pluginsRemove = httpRequest('POST', $httpBase . '/admin/plugins/remove', [], '', $jar);
        check($pluginsRemove['status'] === 404, '1.0.2 plugin remove route returns 404', 'status=' . $pluginsRemove['status']);

        // 2026-12-31（1.0.4）：预览成为基本功能；管理面只读预览流/预览图代理；预览图目录解析修复。
        $pvHlsDir = $httpRoot . '/var/media/hls';
        @mkdir($pvHlsDir . '/rendition_0', 0700, true);
        @mkdir($pvHlsDir . '/preview', 0700, true);
        file_put_contents($pvHlsDir . '/playlist.m3u8', "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:7\n#EXTINF:2.0,\nseg_000001.ts\n");
        file_put_contents($pvHlsDir . '/seg_000001.ts', 'TS-DATA');
        file_put_contents($pvHlsDir . '/master.m3u8', "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1000000\nrendition_0.m3u8\n");
        file_put_contents($pvHlsDir . '/rendition_0.m3u8', "#EXTM3U\n#EXTINF:2.0,\nrendition_0/seg_000001.ts\n");
        file_put_contents($pvHlsDir . '/rendition_0/seg_000001.ts', 'RENDITION-DATA');
        file_put_contents($pvHlsDir . '/preview/shot.jpg', 'JPEG-DATA');
        @touch($pvHlsDir . '/preview/shot.jpg', time() - 5);
        file_put_contents($pvHlsDir . '/notes.txt', 'NOT-PREVIEW');
        $pvOutsideFile = $httpRoot . '/var/media/outside-preview.ts';
        file_put_contents($pvOutsideFile, 'OUTSIDE');
        @symlink($pvOutsideFile, $pvHlsDir . '/evil.ts');
        $pvEmptyDir = $httpRoot . '/var/media/empty-hls';
        @mkdir($pvEmptyDir, 0700, true);
        file_put_contents(
            $httpRoot . '/config/tvlist/pvempty.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/pvempty\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path " . $pvEmptyDir . "\n"
        );
        $pvAbrDir = $httpRoot . '/var/media/abr-hls';
        @mkdir($pvAbrDir, 0700, true);
        file_put_contents($pvAbrDir . '/master.m3u8', "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1000000\nrendition_0.m3u8\n");
        file_put_contents(
            $httpRoot . '/config/tvlist/pvabr.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/pvabr\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path " . $pvAbrDir . "\n"
        );
        $pvPage = httpRequest('GET', $httpBase . '/admin/channels/demo', [], null, $jar);
        check(
            $pvPage['status'] === 200
                && str_contains($pvPage['body'], 'id="svc-preview"')
                && str_contains($pvPage['body'], 'data-preview-video')
                && str_contains($pvPage['body'], 'data-src="/admin/api/v1/channels/demo/preview/playlist.m3u8"')
                && str_contains($pvPage['body'], '/admin/api/v1/channels/demo/preview-image/shot.jpg')
                && str_contains($pvPage['body'], 'hls.light.min.js')
                && !str_contains($pvPage['body'], '<div class="play">▶</div>'),
            '1.0.4 simple detail preview card with real player and image',
            'status=' . $pvPage['status']
        );
        $pvTab = httpRequest('GET', $httpBase . '/admin/channels/demo?tab=preview', [], null, $jar);
        check(
            $pvTab['status'] === 200
                && str_contains($pvTab['body'], 'data-preview-video')
                && str_contains($pvTab['body'], 'HLS 预览')
                && str_contains($pvTab['body'], '<img loading="lazy"')
                && !str_contains($pvTab['body'], '▶'),
            '1.0.4 advanced preview tab uses real player and thumbnails',
            'status=' . $pvTab['status']
        );
        $pvAbrPage = httpRequest('GET', $httpBase . '/admin/channels/pvabr', [], null, $jar);
        check(
            $pvAbrPage['status'] === 200
                && str_contains($pvAbrPage['body'], 'data-src="/admin/api/v1/channels/pvabr/preview/master.m3u8"'),
            '1.0.4 ABR preview selects master.m3u8',
            'status=' . $pvAbrPage['status']
        );
        $pvEmptyPage = httpRequest('GET', $httpBase . '/admin/channels/pvempty', [], null, $jar);
        check(
            $pvEmptyPage['status'] === 200
                && str_contains($pvEmptyPage['body'], 'data-preview-empty')
                && str_contains($pvEmptyPage['body'], '暂无可播放的输出'),
            '1.0.4 preview empty state when no playlist',
            'status=' . $pvEmptyPage['status']
        );
        $pvPlaylist = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/playlist.m3u8', [], null, $jar);
        check(
            $pvPlaylist['status'] === 200
                && str_contains($pvPlaylist['body'], '#EXTM3U')
                && str_contains($pvPlaylist['headers']['content-type'] ?? '', 'application/vnd.apple.mpegurl')
                && str_contains($pvPlaylist['headers']['cache-control'] ?? '', 'no-store'),
            '1.0.4 preview stream route serves playlist with correct type and no-store',
            'status=' . $pvPlaylist['status'] . ' type=' . (string)($pvPlaylist['headers']['content-type'] ?? '')
        );
        $pvMaster = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/master.m3u8', [], null, $jar);
        check($pvMaster['status'] === 200 && str_contains($pvMaster['body'], '#EXT-X-STREAM-INF'), '1.0.4 preview ABR master route');
        $pvNested = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/rendition_0/seg_000001.ts', [], null, $jar);
        check(
            $pvNested['status'] === 200
                && $pvNested['body'] === 'RENDITION-DATA'
                && str_contains($pvNested['headers']['content-type'] ?? '', 'video/mp2t'),
            '1.0.4 preview nested variant segment route',
            'status=' . $pvNested['status']
        );
        $pvAnon = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/playlist.m3u8');
        check($pvAnon['status'] === 401, '1.0.4 preview stream requires admin session (anonymous 401)', 'status=' . $pvAnon['status']);
        $pvLegacy = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/playlist.m3u8', ['Authorization' => 'Bearer test-token']);
        check($pvLegacy['status'] === 403, '1.0.4 preview stream denies legacy bearer token', 'status=' . $pvLegacy['status']);
        $pvTraversal = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/%2e%2e%2fdemo.tvlist', [], null, $jar);
        check(in_array($pvTraversal['status'], [403, 404], true), '1.0.4 preview stream rejects traversal', 'status=' . $pvTraversal['status']);
        $pvSymlink = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/evil.ts', [], null, $jar);
        check(in_array($pvSymlink['status'], [403, 404], true), '1.0.4 preview stream rejects symlink escape', 'status=' . $pvSymlink['status']);
        $pvTxt = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/notes.txt', [], null, $jar);
        check($pvTxt['status'] === 403, '1.0.4 preview stream rejects non-HLS extension', 'status=' . $pvTxt['status']);
        $pvImg = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview-image/shot.jpg', [], null, $jar);
        check(
            $pvImg['status'] === 200
                && $pvImg['body'] === 'JPEG-DATA'
                && str_contains($pvImg['headers']['content-type'] ?? '', 'image/jpeg')
                && str_contains($pvImg['headers']['cache-control'] ?? '', 'no-store'),
            '1.0.4 preview image route serves real thumbnail',
            'status=' . $pvImg['status']
        );
        $pvImgBad = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview-image/notes.txt', [], null, $jar);
        check($pvImgBad['status'] === 403, '1.0.4 preview image rejects non-image extension', 'status=' . $pvImgBad['status']);
        $pvImgTraversal = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview-image/%2e%2e%2fdemo.tvlist', [], null, $jar);
        check(in_array($pvImgTraversal['status'], [403, 404], true), '1.0.4 preview image rejects traversal', 'status=' . $pvImgTraversal['status']);
        $pvApi = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/previews', [], null, $jar);
        $pvApiJson = json_decode($pvApi['body'], true);
        $pvFirst = is_array($pvApiJson['data']['previews'][0] ?? null) ? $pvApiJson['data']['previews'][0] : [];
        check(
            $pvApi['status'] === 200
                && ($pvFirst['name'] ?? '') === 'shot.jpg'
                && ($pvFirst['url'] ?? '') === '/admin/api/v1/channels/demo/preview-image/shot.jpg',
            '1.0.4 previews API resolves real dir and returns image URL',
            substr($pvApi['body'], 0, 160)
        );
        $pvHlsJs = @file_get_contents($root . '/public/assets/vendor/hls.light.min.js');
        $pvHlsLicense = @file_get_contents($root . '/public/assets/vendor/hls.LICENSE');
        $pvAppSrc = (string)@file_get_contents($root . '/public/assets/app.js');
        check(
            is_string($pvHlsJs) && str_contains($pvHlsJs, '1.5.17')
                && is_string($pvHlsLicense) && str_contains($pvHlsLicense, 'Apache License')
                && str_contains($pvAppSrc, 'data-preview-video')
                && str_contains($pvAppSrc, 'canPlayType')
                && str_contains($pvAppSrc, 'Hls.isSupported')
                && str_contains($pvAppSrc, 'visibilitychange')
                && str_contains($pvAppSrc, '重试')
                && str_contains($pvAppSrc, 'hls.destroy')
                && str_contains($pvAppSrc, 'dataset.hlsSrc'),
            '1.0.4 hls.js vendored with license and preview JS wired'
        );
        // 旧 /api/v1 别名（管理会话）同样可读预览流。
        $pvAlias = httpRequest('GET', $httpBase . '/api/v1/channels/demo/preview/playlist.m3u8', [], null, $jar);
        check(
            $pvAlias['status'] === 200 && str_contains($pvAlias['body'], '#EXTM3U'),
            '1.0.4 preview stream alias /api/v1 works with session'
        );
        // 未发布 / publish.policy=none 的频道也能由已登录管理员预览，不改变公开发布状态。
        $pvNoPubDir = $httpRoot . '/var/media/nopub-hls';
        @mkdir($pvNoPubDir, 0700, true);
        file_put_contents($pvNoPubDir . '/playlist.m3u8', "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:1\n#EXTINF:2.0,\nseg_000001.ts\n");
        file_put_contents($pvNoPubDir . '/seg_000001.ts', 'NOPUB');
        file_put_contents(
            $httpRoot . '/config/tvlist/pvnopub.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/pvnopub\n"
            . "#publish.policy none\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path " . $pvNoPubDir . "\n"
        );
        $pvNoPubPage = httpRequest('GET', $httpBase . '/admin/channels/pvnopub', [], null, $jar);
        $pvNoPubStream = httpRequest('GET', $httpBase . '/admin/api/v1/channels/pvnopub/preview/playlist.m3u8', [], null, $jar);
        check(
            $pvNoPubPage['status'] === 200
                && str_contains($pvNoPubPage['body'], 'data-src="/admin/api/v1/channels/pvnopub/preview/playlist.m3u8"')
                && $pvNoPubStream['status'] === 200
                && str_contains($pvNoPubStream['body'], '#EXTM3U'),
            '1.0.4 unpublished policy=none channel previewable by admin only'
        );
        // 未运行(停止)频道：显示真实状态提示，已有切片仍可播放（不伪造运行中）。
        $pvStopDir = $httpRoot . '/var/media/stop-hls';
        @mkdir($pvStopDir, 0700, true);
        file_put_contents($pvStopDir . '/playlist.m3u8', "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:1\n#EXTINF:2.0,\nseg_000001.ts\n");
        file_put_contents($pvStopDir . '/seg_000001.ts', 'STOP');
        file_put_contents(
            $httpRoot . '/config/tvlist/pvstop.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/pvstop\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path " . $pvStopDir . "\n"
        );
        $pvStopPage = httpRequest('GET', $httpBase . '/admin/channels/pvstop', [], null, $jar);
        check(
            $pvStopPage['status'] === 200
                && str_contains($pvStopPage['body'], 'data-preview-state')
                && str_contains($pvStopPage['body'], '频道当前状态')
                && str_contains($pvStopPage['body'], 'data-preview-video'),
            '1.0.4 stopped channel shows state note with readable slices'
        );
        // 预览图支持 webp（preview.format 允许 jpg/png/webp）。
        @mkdir($pvHlsDir . '/preview', 0700, true);
        file_put_contents($pvHlsDir . '/preview/shot.webp', 'WEBP-DATA');
        @touch($pvHlsDir . '/preview/shot.webp', time() - 30);
        $pvWebp = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview-image/shot.webp', [], null, $jar);
        check(
            $pvWebp['status'] === 200
                && $pvWebp['body'] === 'WEBP-DATA'
                && str_contains($pvWebp['headers']['content-type'] ?? '', 'image/webp'),
            '1.0.4 preview image route serves webp',
            'status=' . $pvWebp['status'] . ' type=' . (string)($pvWebp['headers']['content-type'] ?? '')
        );
        // 预览图目录解析：显式 preview.path / 内存盘 <media>/preview/<channel_id> / 旧 <media>/<name>/preview 回落。
        $pvExplicitDir = $httpRoot . '/var/media/custom-preview';
        @mkdir($pvExplicitDir, 0700, true);
        file_put_contents($pvExplicitDir . '/custom.jpg', 'CUSTOM');
        file_put_contents(
            $httpRoot . '/config/tvlist/pvpath.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/pvpath\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path " . $httpRoot . "/var/media/hls\n#preview.path " . $pvExplicitDir . "\n"
        );
        $pvPathApi = json_decode(httpRequest('GET', $httpBase . '/admin/api/v1/channels/pvpath/previews', [], null, $jar)['body'], true);
        check(
            ($pvPathApi['data']['previews'][0]['name'] ?? '') === 'custom.jpg'
                && ($pvPathApi['data']['previews'][0]['url'] ?? '') === '/admin/api/v1/channels/pvpath/preview-image/custom.jpg',
            '1.0.4 preview image dir honors explicit preview.path'
        );
        $pvLegacyDir = $httpRoot . '/var/media/pvlegacy/preview';
        @mkdir($pvLegacyDir, 0700, true);
        file_put_contents($pvLegacyDir . '/legacy.png', 'LEGACY');
        $pvLegacyHls = $httpRoot . '/var/media/legacy-hls';
        @mkdir($pvLegacyHls, 0700, true);
        file_put_contents(
            $httpRoot . '/config/tvlist/pvlegacy.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/pvlegacy\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path " . $pvLegacyHls . "\n"
        );
        $pvLegacyApi = json_decode(httpRequest('GET', $httpBase . '/admin/api/v1/channels/pvlegacy/previews', [], null, $jar)['body'], true);
        check(
            ($pvLegacyApi['data']['previews'][0]['name'] ?? '') === 'legacy.png',
            '1.0.4 preview image dir falls back to legacy media/<name>/preview'
        );
        file_put_contents(
            $httpRoot . '/config/tvlist/pvmem.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/pvmem\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.storage.mode memory\n#outputs.0.storage.mount /dev/shm\n"
            . "#storage.maxBytes 1048576\n"
        );
        $pvMemId = \Streaming\Kernel\ChannelIdResolver::suggest(
            StateStore::open($httpRoot . '/var/state/transcoder.sqlite'),
            $httpRoot . '/config/tvlist',
            'pvmem'
        );
        $pvMemDir = $httpRoot . '/var/media/preview/' . $pvMemId;
        @mkdir($pvMemDir, 0700, true);
        file_put_contents($pvMemDir . '/mem.jpg', 'MEM');
        $pvMemApi = json_decode(httpRequest('GET', $httpBase . '/admin/api/v1/channels/pvmem/previews', [], null, $jar)['body'], true);
        check(
            ($pvMemApi['data']['previews'][0]['name'] ?? '') === 'mem.jpg',
            '1.0.4 preview image dir uses media/preview/<channel_id> for memory output',
            'id=' . $pvMemId
        );
        $diagZip = httpRequest('GET', $httpBase . '/admin/system/diagnostics', [], null, $jar);
        check(
            $diagZip['status'] === 200 && str_starts_with($diagZip['body'], "PK"),
            't419 http diagnostics bundle zip',
            'status=' . $diagZip['status'] . ' bytes=' . strlen($diagZip['body'])
        );
        check(!httpBodyLeaksInternal($diagZip['body']), 't419 http diagnostics no php warnings');

        preg_match('/name="csrf-token" content="([^"]+)"/', $sysPage['body'], $metaCsrfMatch);
        $apiCsrf = (string)($metaCsrfMatch[1] ?? '');

        // 2026-12-31（1.0.5）：预览图手动清理接口（仅管理员会话 + CSRF；API Key/legacy 403）。
        $pvCleanHls = $httpRoot . '/var/media/pvclean-hls';
        @mkdir($pvCleanHls . '/preview', 0700, true);
        file_put_contents($pvCleanHls . '/preview/old.jpg', 'OLD');
        @touch($pvCleanHls . '/preview/old.jpg', time() - 7200);
        file_put_contents($pvCleanHls . '/preview/fresh.jpg', 'FRESH');
        file_put_contents($pvCleanHls . '/preview/notes.txt', 'KEEP');
        file_put_contents(
            $httpRoot . '/config/tvlist/pvclean.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path {$pvCleanHls}\n#preview.retention 1h\n"
        );
        // 先落库频道行，避免首次 requireChannel 触发对账时把测试频道的预览图当作“已停止频道”清掉。
        $pvHttpState = StateStore::open($httpRoot . '/var/state/transcoder.sqlite');
        $pvHttpState->upsertChannel('pvclean', 'transcode', 'pv-demo', false);
        $pvCleanAnon = httpRequest('POST', $httpBase . '/admin/api/v1/channels/pvclean/previews/cleanup', ['Content-Type' => 'application/json'], '{}');
        check($pvCleanAnon['status'] === 401, '1.0.5 preview cleanup anonymous 401', 'status=' . $pvCleanAnon['status']);
        $pvCleanLegacy = httpRequest('POST', $httpBase . '/admin/api/v1/channels/pvclean/previews/cleanup', ['Content-Type' => 'application/json', 'Authorization' => 'Bearer test-token'], '{}');
        check($pvCleanLegacy['status'] === 403, '1.0.5 preview cleanup legacy token 403', 'status=' . $pvCleanLegacy['status']);
        $pvCleanNoCsrf = httpRequest('POST', $httpBase . '/admin/api/v1/channels/pvclean/previews/cleanup', ['Content-Type' => 'application/json'], '{}', $jar);
        check(
            $pvCleanNoCsrf['status'] === 403 && str_contains($pvCleanNoCsrf['body'], 'csrf_invalid'),
            '1.0.5 preview cleanup requires csrf',
            'status=' . $pvCleanNoCsrf['status'] . ' body=' . substr($pvCleanNoCsrf['body'], 0, 120)
        );
        $pvCleanPage = httpRequest('GET', $httpBase . '/admin/channels/pvclean', [], null, $jar);
        check(
            $pvCleanPage['status'] === 200
                && str_contains($pvCleanPage['body'], 'data-action="preview-cleanup"')
                && str_contains($pvCleanPage['body'], '清理过期预览图'),
            '1.0.5 channel detail preview card has cleanup button'
        );
        $pvCleanOk = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/channels/pvclean/previews/cleanup',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            '{}',
            $jar
        );
        $pvCleanOkJson = json_decode($pvCleanOk['body'], true);
        check(
            $pvCleanOk['status'] === 200
                && ($pvCleanOkJson['ok'] ?? false) === true
                && ($pvCleanOkJson['data']['deleted'] ?? -1) === 1
                && ($pvCleanOkJson['data']['reason'] ?? '') === 'cleaned'
                && ($pvCleanOkJson['data']['retention'] ?? 0) === 3600
                && ($pvCleanOkJson['data']['deleted_files'] ?? []) === ['old.jpg']
                && !is_file($pvCleanHls . '/preview/old.jpg')
                && is_file($pvCleanHls . '/preview/fresh.jpg')
                && is_file($pvCleanHls . '/preview/notes.txt'),
            '1.0.5 preview cleanup deletes expired image only',
            'status=' . $pvCleanOk['status'] . ' body=' . substr($pvCleanOk['body'], 0, 200)
        );
        $pvCleanAlias = httpRequest(
            'POST',
            $httpBase . '/api/v1/channels/pvclean/previews/cleanup',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            '{}',
            $jar
        );
        $pvCleanAliasJson = json_decode($pvCleanAlias['body'], true);
        check(
            $pvCleanAlias['status'] === 200 && ($pvCleanAliasJson['data']['deleted'] ?? -1) === 0,
            '1.0.5 preview cleanup legacy alias works with session'
        );
        $pvCleanOffHls = $httpRoot . '/var/media/pvclean-off';
        @mkdir($pvCleanOffHls . '/preview', 0700, true);
        file_put_contents($pvCleanOffHls . '/preview/old.jpg', 'OLD');
        @touch($pvCleanOffHls . '/preview/old.jpg', time() - 7200);
        file_put_contents(
            $httpRoot . '/config/tvlist/pvcleanoff.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path {$pvCleanOffHls}\n#preview.retention off\n"
        );
        $pvHttpState->upsertChannel('pvcleanoff', 'transcode', 'pv-demo-off', false);
        $pvCleanOff = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/channels/pvcleanoff/previews/cleanup',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            '{}',
            $jar
        );
        $pvCleanOffJson = json_decode($pvCleanOff['body'], true);
        check(
            $pvCleanOff['status'] === 200
                && ($pvCleanOffJson['data']['deleted'] ?? -1) === 0
                && ($pvCleanOffJson['data']['reason'] ?? '') === 'retention_off'
                && is_file($pvCleanOffHls . '/preview/old.jpg'),
            '1.0.5 preview cleanup retention off keeps images'
        );
        $pvSharedDir = $httpRoot . '/var/media/pvshared';
        @mkdir($pvSharedDir, 0700, true);
        file_put_contents($pvSharedDir . '/shared.jpg', 'SHARED');
        @touch($pvSharedDir . '/shared.jpg', time() - 7200);
        foreach (['pvshared1', 'pvshared2'] as $pvSharedChan) {
            file_put_contents(
                $httpRoot . '/config/tvlist/' . $pvSharedChan . '.tvlist',
                "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
                . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
                . "#outputs.0.path {$httpRoot}/var/media/{$pvSharedChan}-hls\n#preview.path {$pvSharedDir}\n"
            );
        }
        $pvHttpState->upsertChannel('pvshared1', 'transcode', 'pv-demo-sh1', false);
        $pvHttpState->upsertChannel('pvshared2', 'transcode', 'pv-demo-sh2', false);
        $pvCleanShared = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/channels/pvshared1/previews/cleanup',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            '{}',
            $jar
        );
        check(
            $pvCleanShared['status'] === 409
                && str_contains($pvCleanShared['body'], 'preview.dir_shared')
                && is_file($pvSharedDir . '/shared.jpg'),
            '1.0.5 preview cleanup rejects shared dir',
            'status=' . $pvCleanShared['status'] . ' body=' . substr($pvCleanShared['body'], 0, 160)
        );

        // 1.0.5：预览图空态（未开启 / 已开启待生成）与详情 payload 状态字段。
        $pvDisabledPage = httpRequest('GET', $httpBase . '/admin/channels/pvempty', [], null, $jar);
        check(
            $pvDisabledPage['status'] === 200
                && str_contains($pvDisabledPage['body'], '未开启预览图生成')
                && str_contains($pvDisabledPage['body'], '/admin/channels/pvempty/edit#wiz-preview-card')
                && str_contains($pvDisabledPage['body'], '高级配置 → 预览图'),
            '1.0.5 preview gallery disabled empty state with config entry'
        );
        file_put_contents(
            $httpRoot . '/config/tvlist/pvhbool.tvlist',
            "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path {$httpRoot}/var/media/pvhbool-hls\n#preview.enabled true\n"
        );
        $pvHboolPage = httpRequest('GET', $httpBase . '/admin/channels/pvhbool', [], null, $jar);
        check(
            $pvHboolPage['status'] === 200
                && str_contains($pvHboolPage['body'], '暂无预览图，生成后会显示')
                && str_contains($pvHboolPage['body'], 'data-preview-enabled="1"')
                && str_contains($pvHboolPage['body'], 'data-preview-has-hls="1"')
                && !str_contains($pvHboolPage['body'], '未开启预览图生成'),
            '1.0.5 preview gallery enabled empty state waiting for images',
            'status=' . $pvHboolPage['status']
        );
        $pvHboolApi = httpRequest('GET', $httpBase . '/admin/api/v1/channels/pvhbool', [], null, $jar);
        $pvHboolJson = json_decode($pvHboolApi['body'], true);
        check(
            $pvHboolApi['status'] === 200
                && ($pvHboolJson['data']['preview_enabled'] ?? null) === true
                && ($pvHboolJson['data']['preview_has_hls'] ?? null) === true
                && ($pvHboolJson['data']['preview_retention_seconds'] ?? 0) === 21600,
            '1.0.5 channel detail payload carries preview state'
        );

        $capRefresh = httpRequest(
            'POST',
            $httpBase . '/api/v1/system/capabilities/refresh',
            ['X-CSRF-Token' => $apiCsrf, 'Content-Type' => 'application/json'],
            '{}',
            $jar
        );
        $capRefreshJson = json_decode($capRefresh['body'], true);
        check(
            $capRefresh['status'] === 200 && is_array($capRefreshJson)
                && isset($capRefreshJson['data']['capabilities']['demuxers']),
            't419 http capability refresh',
            'status=' . $capRefresh['status'] . ' body=' . substr($capRefresh['body'], 0, 120)
        );

        $tokenRotateHttp = httpRequest(
            'POST',
            $httpBase . '/api/v1/system/token/rotate',
            ['X-CSRF-Token' => $apiCsrf, 'Content-Type' => 'application/json'],
            '{}',
            $jar
        );
        $tokenRotateJson = json_decode($tokenRotateHttp['body'], true);
        check(
            $tokenRotateHttp['status'] === 200
                && preg_match('/^[0-9a-f]{48}$/', (string)($tokenRotateJson['data']['token'] ?? '')) === 1,
            't450b http token rotate',
            'status=' . $tokenRotateHttp['status'] . ' body=' . substr($tokenRotateHttp['body'], 0, 120)
        );

        // t431 HTTP：创建时指定 channel_id → DB 行、列表、详情、/live/<id>/ 全部一致。
        // 需要真实控制面（写路径），只在 Linux 跑；Windows 不是验收环境，记跳过。
        if (DIRECTORY_SEPARATOR === '/') {
        $idHttpRaw = "#type transcode\n#enabled false\n#inputs.0.url rtmp://127.0.0.1/live/mych\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . "#outputs.0.path " . $httpRoot . "/var/media/hls/mych\n#outputs.0.segment 2\n";
        $idCreate = httpRequest(
            'PUT',
            $httpBase . '/api/v1/channels/mych/config',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode(['raw' => $idHttpRaw, 'if_digest' => '', 'force' => false, 'channel_id' => 'mychid']),
            $jar
        );
        $idCreateJson = json_decode($idCreate['body'], true);
        check(
            $idCreate['status'] === 200 && ($idCreateJson['data']['channel_id'] ?? '') === 'mychid',
            't431 http create with explicit id',
            'status=' . $idCreate['status'] . ' body=' . substr($idCreate['body'], 0, 160)
        );
        $idList = httpRequest('GET', $httpBase . '/api/v1/channels', $apiHeaders);
        $idListJson = json_decode($idList['body'], true);
        $idListRows = is_array($idListJson) && is_array($idListJson['data']['channels'] ?? null) ? $idListJson['data']['channels'] : [];
        $mychRow = array_values(array_filter($idListRows, static fn (array $r): bool => ($r['name'] ?? '') === 'mych'));
        check(($mychRow[0]['channel_id'] ?? '') === 'mychid', 't431 http list shows explicit id', substr($idList['body'], 0, 200));

        $idDetail = httpRequest('GET', $httpBase . '/admin/channels/mych', [], null, $jar);
        check(
            $idDetail['status'] === 200 && str_contains($idDetail['body'], '频道 ID')
                && str_contains($idDetail['body'], '#mychid') && str_contains($idDetail['body'], '发布'),
            't431 http detail shows id and publish url',
            'status=' . $idDetail['status']
        );
        check(!httpBodyLeaksInternal($idDetail['body']), 't431 http detail no php warnings', substr($idDetail['body'], 0, 160));

        // 发布入口页与该频道详情使用同一 /live/<id>/ 口径。
        $publishEntries = json_decode((string)@file_get_contents($publishFile), true);
        $publishEntries = is_array($publishEntries) ? $publishEntries : ['entries' => []];
        $publishEntries['entries'][] = ['id' => 'pub-mych', 'channel' => 'mych', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'url' => '', 'access' => 'intranet'];
        file_put_contents($publishFile, (string)json_encode($publishEntries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $servicesPage = httpRequest('GET', $httpBase . '/admin/services', [], null, $jar);
        check(str_contains($servicesPage['body'], '/live/mychid/'), 't431 http publish url uses channel id', substr($servicesPage['body'], 0, 200));

        $dupHttp = httpRequest(
            'PUT',
            $httpBase . '/api/v1/channels/mychdup/config',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode(['raw' => $idHttpRaw, 'if_digest' => '', 'force' => false, 'channel_id' => 'mychid']),
            $jar
        );
        $dupHttpJson = json_decode($dupHttp['body'], true);
        check(
            ($dupHttpJson['code'] ?? '') === 'channel_id.taken' && $dupHttp['status'] === 422,
            't431 http duplicate id rejected',
            'status=' . $dupHttp['status'] . ' body=' . substr($dupHttp['body'], 0, 300)
                . ' stub_alive=' . var_export((proc_get_status($controlProc)['running'] ?? false), true)
                . ' log=' . substr((string)@file_get_contents($httpRoot . '/var/log/control.log'), -400)
        );
        $suggestHttp = httpRequest('GET', $httpBase . '/api/v1/channels/id/suggest?channel=' . rawurlencode('mych2'), $apiHeaders);
        $suggestJson = json_decode($suggestHttp['body'], true);
        $suggested = (string)($suggestJson['data']['channel_id'] ?? '');
        check(
            $suggestHttp['status'] === 200 && \Streaming\Kernel\ChannelId::isValid($suggested) && $suggested !== 'mychid',
            't431 http suggest id'
        );

        // W74-A：快速创建（5 项）/ 基础修改 PATCH / 服务汇总与更新历史接口（真实 HTTP + 控制面）。
        $quickResp = httpRequest(
            'POST',
            $httpBase . '/api/v1/channels',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode([
                'name' => 'quick1',
                'inputs' => [['url' => 'rtsp://127.0.0.1/live/q1']],
                'profile' => 'h264-360',
                'description' => '快速创建测试',
            ]),
            $jar
        );
        $quickJson = json_decode($quickResp['body'], true);
        check(
            $quickResp['status'] === 200 && ($quickJson['data']['channel'] ?? '') === 'quick1'
                && (string)($quickJson['data']['channel_id'] ?? '') !== ''
                && ($quickJson['data']['description'] ?? '') === '快速创建测试',
            'w74 http quick create channel',
            'status=' . $quickResp['status'] . ' body=' . substr($quickResp['body'], 0, 240)
        );
        $quickRaw = (string)@file_get_contents($httpRoot . '/config/tvlist/quick1.tvlist');
        check(
            str_contains($quickRaw, '#description 快速创建测试') && str_contains($quickRaw, '#outputs.0.type hls')
                && str_contains($quickRaw, '#outputs.0.profile h264-360') && str_contains($quickRaw, '#outputs.0.segment 10')
                && str_contains($quickRaw, '#outputs.0.list 6') && str_contains($quickRaw, '#hls.initTime 1s')
                && str_contains($quickRaw, '#enabled true') && !str_contains($quickRaw, '#publish')
                && !str_contains($quickRaw, '#preview.enabled true'),
            'w74 http quick create writes standard tvlist with defaults',
            $quickRaw
        );
        // W77/T4-80/T4-81：系统 tmpfs API、prepare 幂等、快速创建默认存储（有内存盘 memory + deleteThreshold 1，否则 disk）。
        $tmpfsResp = httpRequest('GET', $httpBase . '/api/v1/system/tmpfs', $apiHeaders);
        $tmpfsJson = json_decode($tmpfsResp['body'], true);
        $tmpfsDefault = (string)($tmpfsJson['data']['default'] ?? '');
        $tmpfsServiceRoot = (string)($tmpfsJson['data']['serviceRoot'] ?? '');
        check(
            $tmpfsResp['status'] === 200 && ($tmpfsJson['ok'] ?? false) === true
                && is_array($tmpfsJson['data']['mounts'] ?? null)
                && $tmpfsServiceRoot !== ''
                && ($tmpfsJson['data']['memorySweepSeconds'] ?? 0) === 15
                && ($tmpfsJson['data']['memoryHotInterval'] ?? 0) === 1,
            'w77 http system tmpfs detect api',
            'status=' . $tmpfsResp['status'] . ' body=' . substr($tmpfsResp['body'], 0, 200)
        );
        if ($tmpfsDefault !== '') {
            check(
                str_contains($quickRaw, '#outputs.0.storage.mode memory') && str_contains($quickRaw, '#outputs.0.deleteThreshold 1')
                    && str_contains($quickRaw, '#outputs.0.pathMode follow') && !str_contains($quickRaw, '#outputs.0.storage.root') && !str_contains($quickRaw, '#outputs.0.path ')
                    && str_contains($quickRaw, '#storage.maxBytes '),
                'w77 http quick create defaults to memory output with deleteThreshold 1',
                $quickRaw
            );
        } else {
            check(
                str_contains($quickRaw, '#outputs.0.storage.mode disk') && str_contains($quickRaw, '#outputs.0.deleteThreshold 3')
                    && str_contains($quickRaw, '#outputs.0.pathMode follow') && !str_contains($quickRaw, '#outputs.0.path '),
                'w77 http quick create defaults to disk output with deleteThreshold 3 when no tmpfs',
                $quickRaw
            );
        }
        $quickDisk = httpRequest(
            'POST',
            $httpBase . '/api/v1/channels',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode([
                'name' => 'quick2',
                'inputs' => [['url' => 'rtsp://127.0.0.1/live/q2']],
                'profile' => 'h264-360',
                'storageMode' => 'disk',
            ]),
            $jar
        );
        $quickDiskRaw = (string)@file_get_contents($httpRoot . '/config/tvlist/quick2.tvlist');
        check(
            $quickDisk['status'] === 200 && str_contains($quickDiskRaw, '#outputs.0.storage.mode disk')
                && str_contains($quickDiskRaw, '#outputs.0.deleteThreshold 3')
                && str_contains($quickDiskRaw, '#outputs.0.path ' . $httpRoot . '/var/media/hls/quick2'),
            'w77 http quick create storageMode disk fallback',
            'status=' . $quickDisk['status'] . ' raw=' . substr($quickDiskRaw, 0, 200)
        );
        $prep1 = httpRequest('POST', $httpBase . '/api/v1/system/tmpfs/prepare', $apiHeaders, '{}');
        $prep1Json = json_decode($prep1['body'], true);
        $prep2 = httpRequest('POST', $httpBase . '/api/v1/system/tmpfs/prepare', $apiHeaders, '{}');
        $prep2Json = json_decode($prep2['body'], true);
        $prepOk = ($prep1['status'] === 200 && ($prep1Json['ok'] ?? false) === true && ($prep2['status'] === 200 && ($prep2Json['ok'] ?? false) === true))
            || ($prep1['status'] === 422 && ($prep1Json['code'] ?? '') === 'storage.tmpfs.unavailable');
        check(
            $prepOk,
            'w77 http system tmpfs prepare idempotent (or unavailable without tmpfs)',
            'p1=' . $prep1['status'] . ' ' . substr($prep1['body'], 0, 160) . ' p2=' . $prep2['status']
        );
        $cleanupResp = httpRequest('POST', $httpBase . '/api/v1/system/tmpfs/cleanup', $apiHeaders, '{}');
        $cleanupJson = json_decode($cleanupResp['body'], true);
        check(
            $cleanupResp['status'] === 200 && ($cleanupJson['ok'] ?? false) === true && is_array($cleanupJson['data']['removed'] ?? null),
            'w77 http system tmpfs cleanup unreferenced',
            'status=' . $cleanupResp['status'] . ' ' . substr($cleanupResp['body'], 0, 160)
        );
        // 快速修改只允许 inputUrl/profile/description；内存通道配额等高级字段不受 PATCH 影响（PATCH 不重置高级配置）。
        $quick2RawBefore = (string)@file_get_contents($httpRoot . '/config/tvlist/quick2.tvlist');
        $quickEmpty = httpRequest(
            'POST',
            $httpBase . '/api/v1/channels',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode(['name' => 'quickbad', 'inputs' => [['url' => '']], 'profile' => 'h264-360']),
            $jar
        );
        check(
            $quickEmpty['status'] === 422 && !is_file($httpRoot . '/config/tvlist/quickbad.tvlist'),
            'w74 http quick create missing url 422 and not created',
            'status=' . $quickEmpty['status'] . ' body=' . substr($quickEmpty['body'], 0, 160)
        );
        $quickList = httpRequest('GET', $httpBase . '/api/v1/channels', $apiHeaders);
        $quickListJson = json_decode($quickList['body'], true);
        $quickRow = [];
        foreach ((array)($quickListJson['data']['channels'] ?? []) as $row) {
            if (is_array($row) && ($row['name'] ?? '') === 'quick1') {
                $quickRow = $row;
                break;
            }
        }
        check(
            ($quickRow['description'] ?? '') === '快速创建测试',
            'w74 http channel list returns description',
            substr($quickList['body'], 0, 200)
        );
        $quickDetail = httpRequest('GET', $httpBase . '/api/v1/channels/quick1', $apiHeaders);
        $quickDetailJson = json_decode($quickDetail['body'], true);
        $quickDigest = (string)($quickDetailJson['data']['config']['digest'] ?? '');
        check(
            $quickDetail['status'] === 200 && ($quickDetailJson['data']['description'] ?? '') === '快速创建测试'
                && is_array($quickDetailJson['data']['service_summary'] ?? null)
                && is_array($quickDetailJson['data']['update_history'] ?? null) && $quickDigest !== '',
            'w74 http channel detail returns description/service_summary/update_history',
            'status=' . $quickDetail['status'] . ' body=' . substr($quickDetail['body'], 0, 200)
        );
        $patchMissing = httpRequest(
            'PATCH',
            $httpBase . '/api/v1/channels/quick1/basic',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode(['description' => '新描述']),
            $jar
        );
        check($patchMissing['status'] === 409, 'w74 http basic patch requires if_digest', 'status=' . $patchMissing['status']);
        $patchWrong = httpRequest(
            'PATCH',
            $httpBase . '/api/v1/channels/quick1/basic',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode(['description' => '新描述', 'if_digest' => 'deadbeef']),
            $jar
        );
        check($patchWrong['status'] === 409, 'w74 http basic patch wrong digest 409', 'status=' . $patchWrong['status']);
        $patchDesc = httpRequest(
            'PATCH',
            $httpBase . '/api/v1/channels/quick1/basic',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode(['description' => '新描述', 'if_digest' => $quickDigest]),
            $jar
        );
        $patchDescJson = json_decode($patchDesc['body'], true);
        check(
            $patchDesc['status'] === 200 && ($patchDescJson['data']['digest'] ?? '') === $quickDigest
                && str_contains((string)@file_get_contents($httpRoot . '/config/tvlist/quick1.tvlist'), '#description 新描述'),
            'w74 http basic patch description keeps digest',
            'status=' . $patchDesc['status'] . ' body=' . substr($patchDesc['body'], 0, 200)
        );
        $patchUrl = httpRequest(
            'PATCH',
            $httpBase . '/api/v1/channels/quick1/basic',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
            (string)json_encode(['inputUrl' => 'rtmp://127.0.0.1/live/q2', 'profile' => 'h264-720', 'if_digest' => $quickDigest]),
            $jar
        );
        $patchUrlJson = json_decode($patchUrl['body'], true);
        $afterPatchRaw = (string)@file_get_contents($httpRoot . '/config/tvlist/quick1.tvlist');
        check(
            $patchUrl['status'] === 200 && ($patchUrlJson['data']['digest'] ?? '') !== $quickDigest
                && str_contains($afterPatchRaw, '#inputs.0.url rtmp://127.0.0.1/live/q2')
                && str_contains($afterPatchRaw, '#outputs.0.profile h264-720')
                && str_contains($afterPatchRaw, '#description 新描述')
                && str_contains($afterPatchRaw, '#outputs.0.segment 10') && str_contains($afterPatchRaw, '#hls.initTime 1s')
                && substr_count($afterPatchRaw, '#description ') === 1,
            'w74 http basic patch url/profile keeps other lines',
            'status=' . $patchUrl['status'] . ' body=' . substr($patchUrl['body'], 0, 200)
        );
        $summaryResp = httpRequest('GET', $httpBase . '/api/v1/channels/quick1/service-summary', $apiHeaders);
        $summaryJson = json_decode($summaryResp['body'], true);
        check(
            $summaryResp['status'] === 200
                && is_array($summaryJson['data'] ?? null)
                && array_key_exists('slices', (array)$summaryJson['data'])
                && array_key_exists('cache', (array)$summaryJson['data'])
                && is_array($summaryJson['data']['update'] ?? null),
            'w74 http service-summary api',
            'status=' . $summaryResp['status'] . ' body=' . substr($summaryResp['body'], 0, 240)
        );
        $historyResp = httpRequest('GET', $httpBase . '/api/v1/channels/quick1/update-history?limit=10', $apiHeaders);
        $historyJson = json_decode($historyResp['body'], true);
        check(
            $historyResp['status'] === 200 && is_array($historyJson['data']['items'] ?? null)
                && array_key_exists('retainedSince', (array)($historyJson['data'] ?? [])),
            'w74 http update-history api',
            'status=' . $historyResp['status'] . ' body=' . substr($historyResp['body'], 0, 200)
        );
        } else {
            foreach ([
                't431 http create with explicit id',
                't431 http list shows explicit id',
                't431 http detail shows id and publish url',
                't431 http detail no php warnings',
                't431 http publish url uses channel id',
                't431 http duplicate id rejected',
                't431 http suggest id',
                'w74 http quick create channel',
                'w74 http quick create writes standard tvlist with defaults',
                'w74 http quick create missing url 422 and not created',
                'w74 http channel list returns description',
                'w74 http channel detail returns description/service_summary/update_history',
                'w74 http basic patch requires if_digest',
                'w74 http basic patch wrong digest 409',
                'w74 http basic patch description keeps digest',
                'w74 http basic patch url/profile keeps other lines',
                'w74 http service-summary api',
                'w74 http update-history api',
            ] as $skipName) {
                check(true, $skipName . ' (linux only)');
            }
        }

        // T4-77 HTTP：运行输出接口（真实请求，断言 JSON 可解析且无 PHP 警告）。
        $badRouteResp = httpRequest('GET', $httpBase . '/api/v1/channels/bad%20name', $apiHeaders);
        check(
            $badRouteResp['status'] === 422 && !httpBodyLeaksInternal($badRouteResp['body']),
            '2026-12-24 http channel route rejects invalid name',
            'status=' . $badRouteResp['status']
        );
        $t477HttpStore = StateStore::open($httpRoot . '/var/state/transcoder.sqlite');
        $t477HttpStore->upsertChannel('runch', 'transcode', 'runch-digest', true);
        $t477HttpStore->setDesiredState('runch', 'on');
        $t477HttpStore->upsertTask('runch:main', 'runch', 'main', 'on', 'runch-hash');
        $t477HttpLogDir = $httpRoot . '/var/log/instances/runch';
        @mkdir($t477HttpLogDir, 0700, true);
        $t477PlainLog = $t477HttpLogDir . '/main.plain.log';
        $t477PlainContent = "line-1\nline-2 中文\nline-3\nline-4\n";
        file_put_contents($t477PlainLog, $t477PlainContent);
        file_put_contents($t477PlainLog . '.cmd', "ffmpeg -loglevel trace\n");
        $t477PlainArgv = ['/usr/bin/ffmpeg', '-loglevel', 'trace', '-i', 'rtsp://user:pass@host/x', '-f', 'hls', 'token=abc'];
        $t477PlainRun = $t477HttpStore->startRun('runch:main', 1, 5001, 5001, 0, 'boot', 'h1', $t477PlainLog, $t477PlainArgv, 'trace', true);
        $t477HttpStore->finishRun($t477PlainRun, 'EXITED', 1, null);
        $t477SecretLog = $t477HttpLogDir . '/main.secret.log';
        file_put_contents($t477SecretLog, "auth rtsp://user:pass@host token=tokenval password=pw\n");
        $t477SecretRun = $t477HttpStore->startRun('runch:main', 2, 5002, 5002, 0, 'boot', 'h2', $t477SecretLog, ['/usr/bin/ffmpeg', '-i', 'rtsp://user:pass@host/x'], 'info', true);
        $t477HttpStore->finishRun($t477SecretRun, 'EXITED', 0, null);
        $t477KillLog = $t477HttpLogDir . '/main.kill.log';
        file_put_contents($t477KillLog, "boom\n");
        $t477KillRun = $t477HttpStore->startRun('runch:main', 3, 5003, 5003, 0, 'boot', 'h3', $t477KillLog, ['/usr/bin/ffmpeg', '-loglevel', 'trace'], 'trace', true);
        $t477HttpStore->finishRun($t477KillRun, 'EXITED', null, 9);
        $t477MissingLog = $t477HttpLogDir . '/missing.log';
        $t477MissingRun = $t477HttpStore->startRun('runch:main', 4, 5004, 5004, 0, 'boot', 'h4', $t477MissingLog, ['/usr/bin/ffmpeg'], 'info', true);
        $t477HttpStore->finishRun($t477MissingRun, 'EXITED', 0, null);
        $t477HttpStore->pdo()->exec("UPDATE task_runs SET started_at = 100, ended_at = 100 WHERE id = '{$t477PlainRun}'");
        $t477HttpStore->pdo()->exec("UPDATE task_runs SET started_at = 200, ended_at = 200 WHERE id = '{$t477SecretRun}'");
        $t477HttpStore->pdo()->exec("UPDATE task_runs SET started_at = 300, ended_at = 300 WHERE id = '{$t477KillRun}'");
        $t477HttpStore->pdo()->exec("UPDATE task_runs SET started_at = 400, ended_at = 400 WHERE id = '{$t477MissingRun}'");
        // 升级前历史运行：无 argv/log 元数据。
        $t477HttpStore->pdo()->exec("INSERT INTO task_runs (id, task_id, attempt, state, started_at, ended_at, log_path) VALUES ('run_oldhist', 'runch:main', 9, 'STOPPED', 50, 50, NULL)");
        $t477RunsResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs?limit=50', $apiHeaders);
        $t477RunsJson = json_decode($t477RunsResp['body'], true);
        $t477RunsList = is_array($t477RunsJson['data']['runs'] ?? null) ? $t477RunsJson['data']['runs'] : [];
        $t477ByRun = [];
        foreach ($t477RunsList as $t477RunRow) {
            if (is_array($t477RunRow) && isset($t477RunRow['id'])) {
                $t477ByRun[(string)$t477RunRow['id']] = $t477RunRow;
            }
        }
        $t477PlainRow = $t477ByRun[$t477PlainRun] ?? [];
        check(
            $t477RunsResp['status'] === 200 && !httpBodyLeaksInternal($t477RunsResp['body'])
                && is_array($t477RunsJson),
            't477 http runs list json no warnings',
            substr($t477RunsResp['body'], 0, 200)
        );
        check(
            ($t477PlainRow['has_argv'] ?? false) === true
                && ($t477PlainRow['exit_reason'] ?? '') === 'exit_code'
                && ($t477PlainRow['log_available'] ?? false) === true
                && (int)($t477PlainRow['log_bytes'] ?? -1) === strlen($t477PlainContent)
                && ($t477PlainRow['log_level'] ?? '') === 'trace'
                && ($t477PlainRow['log_full'] ?? null) === true,
            't477 http runs list has_argv/exit_reason/log_available/log_bytes',
            json_encode($t477PlainRow)
        );
        check(
            !array_key_exists('log_path', $t477PlainRow) && !str_contains($t477RunsResp['body'], $t477HttpLogDir),
            't477 http runs list hides absolute log path and argv'
        );
        $t477OldRow = $t477ByRun['run_oldhist'] ?? [];
        check(
            ($t477OldRow['has_argv'] ?? true) === false && ($t477OldRow['argv_recorded'] ?? true) === false,
            't477 http history run argv_recorded false'
        );
        $t477MissingRow = $t477ByRun[$t477MissingRun] ?? [];
        check(($t477MissingRow['log_available'] ?? true) === false && (int)($t477MissingRow['log_bytes'] ?? -1) === 0, 't477 http missing log marked unavailable');
        check(
            is_array($t477RunsJson['data']['retention'] ?? null)
                && array_key_exists('keep_days', $t477RunsJson['data']['retention'])
                && array_key_exists('hint', $t477RunsJson['data']['retention']),
            't477 http runs list retention info'
        );
        // 单次运行详情：脱敏 argv/命令、日志位置、.cmd、级别、完整标记、日志元数据。
        $t477DetailResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477PlainRun, $apiHeaders);
        $t477DetailJson = json_decode($t477DetailResp['body'], true);
        $t477Detail = is_array($t477DetailJson['data']['run'] ?? null) ? $t477DetailJson['data']['run'] : [];
        check(
            $t477DetailResp['status'] === 200 && !httpBodyLeaksInternal($t477DetailResp['body'])
                && ($t477Detail['argv_recorded'] ?? false) === true,
            't477 http run detail json',
            substr($t477DetailResp['body'], 0, 200)
        );
        check(
            is_array($t477Detail['argv'] ?? null)
                && in_array('rtsp://***:***@host/x', $t477Detail['argv'], true)
                && in_array('token=***', $t477Detail['argv'], true)
                && !str_contains((string)($t477Detail['command'] ?? ''), 'user:pass')
                && !str_contains((string)($t477Detail['command'] ?? ''), 'abc'),
            't477 http run detail argv and command sanitized'
        );
        check(
            ($t477Detail['log_path'] ?? '') === realpath($t477PlainLog)
                && ($t477Detail['cmd_path'] ?? '') === realpath($t477PlainLog) . '.cmd'
                && ($t477Detail['cmd_available'] ?? false) === true
                && ($t477Detail['log_level'] ?? '') === 'trace'
                && ($t477Detail['log_full'] ?? null) === true
                && (int)($t477Detail['log_lines'] ?? -1) === 4
                && (int)($t477Detail['log_bytes'] ?? -1) === strlen($t477PlainContent),
            't477 http run detail path/cmd/level/lines',
            json_encode($t477Detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $t477OldDetailResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/run_oldhist', $apiHeaders);
        $t477OldDetail = json_decode($t477OldDetailResp['body'], true)['data']['run'] ?? [];
        check(
            $t477OldDetailResp['status'] === 200 && ($t477OldDetail['argv_recorded'] ?? true) === false
                && array_key_exists('argv', $t477OldDetail) && $t477OldDetail['argv'] === null
                && array_key_exists('log_path', $t477OldDetail) && $t477OldDetail['log_path'] === null,
            't477 http history run detail does not fabricate argv',
            'status=' . $t477OldDetailResp['status'] . ' body=' . substr($t477OldDetailResp['body'], 0, 300)
        );
        // 分块读取：offset/limit 拼接与日志原文件逐字节一致；download=1 一致。
        $t477ChunkCat = '';
        $t477Offset = 0;
        $t477ChunkOk = true;
        $t477ChunkErr = '';
        for ($t477I = 0; $t477I < 50; $t477I++) {
            $t477ChunkResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477PlainRun . '/log?offset=' . $t477Offset . '&limit=7', $apiHeaders);
            $t477ChunkJson = json_decode($t477ChunkResp['body'], true);
            $t477ChunkData = is_array($t477ChunkJson['data'] ?? null) ? $t477ChunkJson['data'] : [];
            if ($t477ChunkResp['status'] !== 200 || httpBodyLeaksInternal($t477ChunkResp['body']) || ($t477ChunkData['available'] ?? false) !== true) {
                $t477ChunkOk = false;
                $t477ChunkErr = 'i=' . $t477I . ' status=' . $t477ChunkResp['status'] . ' body=' . substr($t477ChunkResp['body'], 0, 300);
                break;
            }
            $t477ChunkCat .= (string)($t477ChunkData['content'] ?? '');
            $t477Next = (int)($t477ChunkData['next_offset'] ?? -1);
            if (($t477ChunkData['eof'] ?? false) === true) {
                break;
            }
            if ($t477Next <= $t477Offset) {
                $t477ChunkOk = false;
                break;
            }
            $t477Offset = $t477Next;
        }
        check(
            $t477ChunkOk && $t477ChunkCat === $t477PlainContent,
            't477 http log chunk concatenation equals original file',
            'ok=' . var_export($t477ChunkOk, true) . ' err=' . $t477ChunkErr . ' cat=' . bin2hex(substr($t477ChunkCat, 0, 120)) . ' want=' . bin2hex(substr($t477PlainContent, 0, 120))
        );
        $t477DlResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477PlainRun . '/log?download=1', $apiHeaders);
        check(
            $t477DlResp['status'] === 200 && $t477DlResp['body'] === $t477PlainContent
                && str_contains((string)($t477DlResp['headers']['content-disposition'] ?? ''), 'attachment'),
            't477 http log download equals full content'
        );
        $t477SecretDl = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477SecretRun . '/log?download=1', $apiHeaders);
        $t477SecretChunk = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477SecretRun . '/log?offset=0&limit=4096', $apiHeaders);
        check(
            $t477SecretDl['status'] === 200 && !str_contains($t477SecretDl['body'], 'user:pass')
                && !str_contains($t477SecretDl['body'], 'tokenval') && !str_contains($t477SecretDl['body'], 'password=pw')
                && str_contains($t477SecretDl['body'], 'rtsp://***:***@host') && str_contains($t477SecretDl['body'], 'token=***'),
            't477 http log download sanitizes credentials',
            substr($t477SecretDl['body'], 0, 200)
        );
        check(
            $t477SecretChunk['status'] === 200 && !str_contains($t477SecretChunk['body'], 'user:pass')
                && str_contains($t477SecretChunk['body'], 'rtsp://***:***@host'),
            't477 http log chunk sanitizes credentials'
        );
        $t477MissingLogResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477MissingRun . '/log?offset=0&limit=100', $apiHeaders);
        $t477MissingLogJson = json_decode($t477MissingLogResp['body'], true);
        check(
            $t477MissingLogResp['status'] === 200 && ($t477MissingLogJson['data']['available'] ?? true) === false
                && ($t477MissingLogJson['data']['content'] ?? 'x') === ''
                && !httpBodyLeaksInternal($t477MissingLogResp['body']),
            't477 http missing log chunk returns available false'
        );
        $t477MissingDl = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477MissingRun . '/log?download=1', $apiHeaders);
        check($t477MissingDl['status'] === 404 && !httpBodyLeaksInternal($t477MissingDl['body']), 't477 http missing log download 404');
        // 2026-12-24：故障快照的“下载完整日志”必须返回原日志全文（不是首尾快照，也不截断）。
        // 使用独立任务，避免改变 runch 的“最新运行”断言。
        $t477HttpStore->upsertTask('incdl:main', 'incdl', 'main', 'on', 'incdl-hash');
        $t477IncidentLogDir = $httpRoot . '/var/log/instances/incdl';
        @mkdir($t477IncidentLogDir, 0700, true);
        $t477IncidentLog = $t477IncidentLogDir . '/main.incident.log';
        $t477IncidentContent = '';
        for ($t477I = 0; $t477I < 2000; $t477I++) {
            $t477IncidentContent .= 'incident line ' . $t477I . ' ' . str_repeat('x', 60) . "\n";
        }
        file_put_contents($t477IncidentLog, $t477IncidentContent);
        $t477IncidentRun = $t477HttpStore->startRun('incdl:main', 1, 5009, 5009, 0, 'boot', 'h9', $t477IncidentLog, [], 'info', true);
        $t477HttpStore->finishRun($t477IncidentRun, 'EXITED', 1, null);
        $t477IncidentId = (new \Streaming\Kernel\IncidentRecorder($t477HttpStore))->capture('incdl', ['id' => 'incdl:main'], 'task.exited', 1, null);
        $t477IncidentDl = httpRequest('GET', $httpBase . '/api/v1/incidents/' . $t477IncidentId . '/download', $apiHeaders);
        check(
            $t477IncidentDl['status'] === 200 && $t477IncidentDl['body'] === $t477IncidentContent
                && strlen($t477IncidentDl['body']) > 65536
                && str_contains((string)($t477IncidentDl['headers']['content-disposition'] ?? ''), 'attachment'),
            '2026-12-24 http incident download returns full log (not snapshot)',
            'status=' . $t477IncidentDl['status'] . ' len=' . strlen($t477IncidentDl['body'])
                . ' want=' . strlen($t477IncidentContent)
        );
        // 2026-12-24：运行输出下载同样必须返回 158,890 字节原日志全文（不只覆盖 incident 路径）。
        $t477RunDlDir = $httpRoot . '/var/log/instances/rundl';
        @mkdir($t477RunDlDir, 0700, true);
        $t477RunDlLog = $t477RunDlDir . '/main.big.log';
        file_put_contents($t477RunDlLog, $t477IncidentContent);
        $t477HttpStore->upsertTask('rundl:main', 'rundl', 'main', 'on', 'rundl-hash');
        $t477RunDlId = $t477HttpStore->startRun('rundl:main', 1, 5010, 5010, 0, 'boot', 'h10', $t477RunDlLog, [], 'info', true);
        $t477RunDlResp = httpRequest('GET', $httpBase . '/api/v1/channels/rundl/runs/' . $t477RunDlId . '/log?download=1', $apiHeaders);
        check(
            $t477RunDlResp['status'] === 200 && $t477RunDlResp['body'] === $t477IncidentContent
                && strlen($t477RunDlResp['body']) === 158890
                && str_contains((string)($t477RunDlResp['headers']['content-disposition'] ?? ''), 'attachment'),
            '2026-12-24 http run log download returns full 158890-byte file',
            'status=' . $t477RunDlResp['status'] . ' len=' . strlen($t477RunDlResp['body'])
        );
        foreach (['offset=-1' => 400, 'limit=abc' => 400, 'limit=0' => 400, 'limit=99999999' => 400] as $t477Query => $t477Code) {
            $t477BadResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/' . $t477PlainRun . '/log?' . $t477Query, $apiHeaders);
            check($t477BadResp['status'] === $t477Code && !httpBodyLeaksInternal($t477BadResp['body']), 't477 http bad log param 400 ' . $t477Query);
        }
        $t477MissingRunResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/runs/run_nope', $apiHeaders);
        check($t477MissingRunResp['status'] === 404 && !httpBodyLeaksInternal($t477MissingRunResp['body']), 't477 http unknown run 404');
        $t477OtherChannelResp = httpRequest('GET', $httpBase . '/api/v1/channels/demo/runs/' . $t477PlainRun, $apiHeaders);
        check($t477OtherChannelResp['status'] === 404, 't477 http run belongs to channel only');
        // 异常退出摘要：正常停止为空，信号终止有摘要与原因。
        $t477ExitResp = httpRequest('GET', $httpBase . '/api/v1/channels/runch/exit-summary', $apiHeaders);
        $t477ExitJson = json_decode($t477ExitResp['body'], true);
        $t477Summary = is_array($t477ExitJson['data']['summary'] ?? null) ? $t477ExitJson['data']['summary'] : null;
        check(
            $t477ExitResp['status'] === 200 && !httpBodyLeaksInternal($t477ExitResp['body'])
                && ($t477ExitJson['data']['abnormal'] ?? false) === true
                && $t477Summary !== null,
            't477 http exit-summary abnormal json',
            substr($t477ExitResp['body'], 0, 200)
        );
        check(
            ($t477Summary['run_id'] ?? '') === $t477KillRun && ($t477Summary['exit_signal'] ?? 0) === 9
                && array_key_exists('exit_code', $t477Summary) && $t477Summary['exit_code'] === null
                && ($t477Summary['exit_reason'] ?? '') === 'signal'
                && str_contains((string)($t477Summary['reason_text'] ?? ''), 'SIGKILL')
                && !array_key_exists('log_path', $t477Summary),
            't477 http exit-summary kill -9 signal and reason',
            json_encode($t477Summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $t477HttpStore->upsertChannel('runnormal', 'transcode', 'runnormal-digest', true);
        $t477HttpStore->upsertTask('runnormal:main', 'runnormal', 'main', 'on', 'rn-hash');
        $t477NormRun = $t477HttpStore->startRun('runnormal:main', 1, 6001, 6001, 0, 'boot', 'n1', '', ['/usr/bin/ffmpeg'], 'info', true);
        $t477HttpStore->finishRun($t477NormRun, 'STOPPED', null, 15);
        $t477NormResp = httpRequest('GET', $httpBase . '/api/v1/channels/runnormal/exit-summary', $apiHeaders);
        $t477NormJson = json_decode($t477NormResp['body'], true);
        check(
            $t477NormResp['status'] === 200 && ($t477NormJson['data']['abnormal'] ?? true) === false
                && array_key_exists('summary', (array)($t477NormJson['data'] ?? []))
                && $t477NormJson['data']['summary'] === null,
            't477 http exit-summary normal stop empty',
            substr($t477NormResp['body'], 0, 240)
        );
        // 非法频道级日志记录设置经 HTTP 保存返回 422；全局非布尔 log_ffmpeg_full 也 422。
        if (DIRECTORY_SEPARATOR === '/') {
            $t477DemoCfgResp = httpRequest('GET', $httpBase . '/api/v1/channels/demo/config', $apiHeaders);
            $t477DemoCfgJson = json_decode($t477DemoCfgResp['body'], true);
            $t477DemoRaw = (string)($t477DemoCfgJson['data']['config']['raw'] ?? '');
            $t477DemoDigest = (string)($t477DemoCfgJson['data']['config']['digest'] ?? '');
            $t477BadCfg = httpRequest(
                'PUT',
                $httpBase . '/api/v1/channels/demo/config',
                ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
                (string)json_encode(['raw' => rtrim($t477DemoRaw) . "\n#log.ffmpegLevel loud\n", 'if_digest' => $t477DemoDigest]),
                $jar
            );
            $t477BadCfgJson = json_decode($t477BadCfg['body'], true);
            $t477BadFields = array_column((array)($t477BadCfgJson['errors'] ?? []), 'field');
            check(
                $t477BadCfg['status'] === 422 && ($t477BadCfgJson['code'] ?? '') === 'config.invalid'
                    && in_array('log.ffmpegLevel', $t477BadFields, true)
                    && !httpBodyLeaksInternal($t477BadCfg['body']),
                't477 http invalid channel log level 422',
                'status=' . $t477BadCfg['status'] . ' body=' . substr($t477BadCfg['body'], 0, 240)
            );
            $t477BadFullCfg = httpRequest(
                'PUT',
                $httpBase . '/api/v1/channels/demo/config',
                ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
                (string)json_encode(['raw' => rtrim($t477DemoRaw) . "\n#log.fullOutput maybe\n", 'if_digest' => $t477DemoDigest]),
                $jar
            );
            $t477BadFullJson = json_decode($t477BadFullCfg['body'], true);
            check(
                $t477BadFullCfg['status'] === 422 && in_array('log.fullOutput', array_column((array)($t477BadFullJson['errors'] ?? []), 'field'), true),
                't477 http invalid channel fullOutput 422',
                'status=' . $t477BadFullCfg['status'] . ' body=' . substr($t477BadFullCfg['body'], 0, 240)
            );
            $t477BadSettings = httpRequest(
                'POST',
                $httpBase . '/api/v1/system/settings',
                ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf],
                (string)json_encode(['runtime' => ['log_ffmpeg_full' => 'true']]),
                $jar
            );
            $t477BadSettingsJson = json_decode($t477BadSettings['body'], true);
            check(
                $t477BadSettings['status'] === 422 && ($t477BadSettingsJson['code'] ?? '') === 'settings.invalid',
                't477 http non-bool log_ffmpeg_full 422',
                'status=' . $t477BadSettings['status'] . ' body=' . substr($t477BadSettings['body'], 0, 200)
            );
        }
        // 频道详情里的 runs 同样不含日志绝对路径。
        $t477DetailChannel = httpRequest('GET', $httpBase . '/api/v1/channels/runch', $apiHeaders);
        $t477DetailChannelJson = json_decode($t477DetailChannel['body'], true);
        $t477ChannelRuns = is_array($t477DetailChannelJson['data']['runs'] ?? null) ? $t477DetailChannelJson['data']['runs'] : [];
        $t477ChannelRunLeaks = false;
        foreach ($t477ChannelRuns as $t477ChannelRun) {
            if (is_array($t477ChannelRun) && array_key_exists('log_path', $t477ChannelRun)) {
                $t477ChannelRunLeaks = true;
            }
        }
        check($t477DetailChannel['status'] === 200 && !$t477ChannelRunLeaks, 't477 http channel detail runs hide log_path');

        // T4-78 HTTP：真实请求「运行输出」页面与快捷入口，断言页面来自真实 run 数据且无警告/技术词泄漏。
        $t478OutPage = httpRequest(
            'GET',
            $httpBase . '/admin/channels/runch?tab=outputruns&run_id=' . rawurlencode($t477PlainRun) . '&reason=1',
            [],
            null,
            $jar
        );
        check(
            $t478OutPage['status'] === 200 && !httpBodyLeaksInternal($t478OutPage['body'])
                && str_contains($t478OutPage['body'], '运行输出')
                && str_contains($t478OutPage['body'], '本次运行的完整指令')
                && str_contains($t478OutPage['body'], 'id="run-output-command"')
                && str_contains($t478OutPage['body'], 'rtsp://***:***@host/x')
                && str_contains($t478OutPage['body'], 'token=***')
                && !str_contains($t478OutPage['body'], 'user:pass')
                && !str_contains($t478OutPage['body'], 'token=abc')
                && str_contains($t478OutPage['body'], 'data-action="run-output-save"')
                && str_contains($t478OutPage['body'], 'data-action="run-output-max"')
                && str_contains($t478OutPage['body'], '<option value="trace">')
                && str_contains($t478OutPage['body'], 'id="exit-summary" open>')
                && str_contains($t478OutPage['body'], '异常退出摘要')
                && str_contains($t478OutPage['body'], $t477PlainLog)
                && str_contains($t478OutPage['body'], $t477PlainLog . '.cmd')
                && str_contains($t478OutPage['body'], 'tab=outputruns&amp;run_id=' . $t477PlainRun),
            't478 http outputruns page uses real run data',
            'status=' . $t478OutPage['status'] . ' body=' . substr($t478OutPage['body'], 0, 240)
        );
        $t478OutDefault = httpRequest('GET', $httpBase . '/admin/channels/runch?tab=outputruns', [], null, $jar);
        check(
            $t478OutDefault['status'] === 200 && !httpBodyLeaksInternal($t478OutDefault['body'])
                && str_contains($t478OutDefault['body'], '输出记录设置')
                && str_contains($t478OutDefault['body'], '日志文件不可用'),
            't478 http outputruns default selects latest run (missing log)',
            'status=' . $t478OutDefault['status'] . ' body=' . substr($t478OutDefault['body'], 0, 200)
        );
        $t478LogsPage = httpRequest('GET', $httpBase . '/admin/channels/runch?tab=logs', [], null, $jar);
        check(
            $t478LogsPage['status'] === 200 && !httpBodyLeaksInternal($t478LogsPage['body'])
                && str_contains($t478LogsPage['body'], '异常退出摘要')
                && str_contains($t478LogsPage['body'], '完整输出')
                && str_contains($t478LogsPage['body'], 'tab=outputruns&amp;run_id=')
                && !str_contains($t478LogsPage['body'], 'user:pass')
                && !str_contains($t478LogsPage['body'], 'token=tokenval'),
            't478 http logs tab exit summary and full output shortcut',
            'status=' . $t478LogsPage['status'] . ' body=' . substr($t478LogsPage['body'], 0, 240)
        );
        $t478OverviewPage = httpRequest('GET', $httpBase . '/admin/channels/runch?tab=overview', [], null, $jar);
        check(
            $t478OverviewPage['status'] === 200 && !httpBodyLeaksInternal($t478OverviewPage['body'])
                && !str_contains($t478OverviewPage['body'], '本次运行的完整指令')
                && !str_contains($t478OverviewPage['body'], 'run-output-command')
                && !str_contains($t478OverviewPage['body'], $t477PlainLog)
                && !str_contains($t478OverviewPage['body'], 'run-output-log'),
            't478 http overview hides command and log path',
            'status=' . $t478OverviewPage['status'] . ' body=' . substr($t478OverviewPage['body'], 0, 200)
        );
        $t478RunsPage = httpRequest('GET', $httpBase . '/admin/channels/runch?tab=runs', [], null, $jar);
        check(
            $t478RunsPage['status'] === 200 && !httpBodyLeaksInternal($t478RunsPage['body'])
                && str_contains($t478RunsPage['body'], '指令')
                && str_contains($t478RunsPage['body'], 'tab=outputruns&amp;run_id='),
            't478 http runs tab instruction shortcut',
            'status=' . $t478RunsPage['status'] . ' body=' . substr($t478RunsPage['body'], 0, 200)
        );
        $t478BadRunPage = httpRequest('GET', $httpBase . '/admin/channels/runch?tab=outputruns&run_id=run_nope', [], null, $jar);
        check(
            $t478BadRunPage['status'] === 200 && !httpBodyLeaksInternal($t478BadRunPage['body'])
                && str_contains($t478BadRunPage['body'], '运行输出'),
            't478 http invalid run_id falls back to latest',
            'status=' . $t478BadRunPage['status']
        );

        // T4-79 D1 HTTP：带凭据源在频道列表/详情/运行输出/源池/服务访问页面均不出现明文口令/令牌，仅显示 *** 掩码。
        $d1HttpSource = 'rtsp://alice:s3cret@127.0.0.1:9554/live?token=abc123';
        $d1HttpMasked = 'rtsp://***:***@127.0.0.1:9554/live?token=***';
        file_put_contents(
            $httpRoot . '/config/tvlist/credch.tvlist',
            "#type transcode\n#inputs.0.url {$d1HttpSource}\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
            . '#outputs.0.path ' . $httpRoot . "/var/media/hls-cred\n#outputs.0.segment 2\n"
        );
        $t477HttpStore->upsertChannel('credch', 'transcode', 'cred-digest', true);
        $d1Pages = [
            'list' => httpRequest('GET', $httpBase . '/admin/channels', [], null, $jar),
            'detail' => httpRequest('GET', $httpBase . '/admin/channels/credch', [], null, $jar),
            'outputruns' => httpRequest('GET', $httpBase . '/admin/channels/credch?tab=outputruns', [], null, $jar),
            'sources' => httpRequest('GET', $httpBase . '/admin/channels/credch?tab=sources', [], null, $jar),
            'services' => httpRequest('GET', $httpBase . '/admin/services', [], null, $jar),
        ];
        foreach ($d1Pages as $d1PageName => $d1PageResp) {
            check(
                $d1PageResp['status'] === 200 && !httpBodyLeaksInternal($d1PageResp['body'])
                    && !str_contains($d1PageResp['body'], 's3cret') && !str_contains($d1PageResp['body'], 'abc123')
                    && ($d1PageName === 'services' || str_contains($d1PageResp['body'], $d1HttpMasked)),
                'd1 http ' . $d1PageName . ' page masks source credentials',
                'status=' . $d1PageResp['status'] . ' body=' . substr($d1PageResp['body'], 0, 200)
            );
        }
        check(
            str_contains($d1Pages['list']['body'], 'data-search="credch ' . $d1HttpMasked . '"')
                && str_contains($d1Pages['list']['body'], 'title="' . $d1HttpMasked . '"'),
            'd1 http channel list data-search and title masked',
            'body=' . substr($d1Pages['list']['body'], 0, 200)
        );

        // T4-50：错误页与响应头不回显技术栈/版本。
        $missingPage = httpRequest('GET', $httpBase . '/no-such-page');
        check($missingPage['status'] === 404, 't450 unknown page 404');
        check(
            preg_match('/PHP|SQLite|ffmpeg|ffprobe|Caddy|FrankenPHP|X-Powered-By/i', $missingPage['body']) === 0,
            't450 error page has no tech stack',
            substr($missingPage['body'], 0, 160)
        );
        check(!isset($missingPage['headers']['x-powered-by']), 't450 no x-powered-by header');

        // T4-27/28/29：API 质量字段、质量窗口、故障快照端点。
        $channelsApi = httpRequest('GET', $httpBase . '/api/v1/channels', $apiHeaders);
        $channelsJson = json_decode($channelsApi['body'], true);
        $firstChannel = is_array($channelsJson['data']['channels'][0] ?? null) ? $channelsJson['data']['channels'][0] : [];
        check($channelsApi['status'] === 200 && array_key_exists('quality', $firstChannel), 't427 api channels quality field');
        $incidentsApi = httpRequest('GET', $httpBase . '/api/v1/channels/demo/incidents', $apiHeaders);
        $incidentsJson = json_decode($incidentsApi['body'], true);
        check($incidentsApi['status'] === 200 && is_array($incidentsJson['data']['incidents'] ?? null), 't429 api incidents');
        $monitorPage = httpRequest('GET', $httpBase . '/admin/monitor?window=7d', [], null, $jar);
        check($monitorPage['status'] === 200 && str_contains($monitorPage['body'], '输出质量历史'), 't428 monitor quality window');

        // BL-10（2026-12-30）：系统 API —— OpenAPI、频道列表 summary、API Key 管理与鉴权。
        $hBl10AnonPage = httpRequest('GET', $httpBase . '/admin/system/api');
        check(
            $hBl10AnonPage['status'] === 303 && ($hBl10AnonPage['headers']['location'] ?? '') === '/admin/signin',
            'bl10 http api page requires login'
        );
        $hBl10Page = httpRequest('GET', $httpBase . '/admin/system/api', [], null, $jar);
        $hBl10PageNeedles = ['API Key 管理', 'API 文档', '/admin/api/v1/openapi.json', 'channels:read', 'GET /admin/api/v1/channels', 'href="/admin/system/api"', 'API 与集成', 'PENDING'];
        $hBl10PageMissing = array_values(array_filter($hBl10PageNeedles, static fn (string $n): bool => !str_contains($hBl10Page['body'], $n)));
        check(
            $hBl10Page['status'] === 200
                && $hBl10PageMissing === []
                && !httpBodyLeaksInternal($hBl10Page['body']),
            'bl10 http api page renders management and docs',
            'status=' . $hBl10Page['status'] . ' missing=' . implode('|', $hBl10PageMissing) . ' leak=' . (httpBodyLeaksInternal($hBl10Page['body']) ? '1' : '0')
        );

        $hBl10SpecResp = httpRequest('GET', $httpBase . '/admin/api/v1/openapi.json');
        $hBl10Spec = json_decode($hBl10SpecResp['body'], true);
        check(
            $hBl10SpecResp['status'] === 200
                && is_array($hBl10Spec)
                && ($hBl10Spec['openapi'] ?? '') === '3.0.3'
                && ($hBl10Spec['info']['version'] ?? '') === trim((string)file_get_contents($root . '/VERSION'))
                && isset($hBl10Spec['paths']['/channels']['get'])
                && (($hBl10Spec['components']['securitySchemes']['apiKeyAuth']['name'] ?? '') === 'X-API-Token')
                && (($hBl10Spec['components']['securitySchemes']['cookieAuth']['in'] ?? '') === 'cookie')
                && in_array('PENDING', $hBl10Spec['components']['schemas']['ChannelSummary']['properties']['observed_state']['enum'] ?? [], true)
                && str_contains($hBl10SpecResp['body'], 'summary 契约')
                && !str_contains($hBl10SpecResp['body'], 'test-token')
                && !str_contains($hBl10SpecResp['body'], 'secret_hash'),
            'bl10 http openapi public json',
            substr($hBl10SpecResp['body'], 0, 160)
        );
        $hBl10SpecAlias = httpRequest('GET', $httpBase . '/api/v1/openapi.json');
        check($hBl10SpecAlias['status'] === 200 && str_contains($hBl10SpecAlias['body'], '"openapi"'), 'bl10 http openapi alias');

        $hBl10Legacy = httpRequest('GET', $httpBase . '/api/v1/channels', $apiHeaders);
        $hBl10LegacyJson = json_decode($hBl10Legacy['body'], true);
        $hBl10LegacyChannel = is_array($hBl10LegacyJson['data']['channels'][0] ?? null) ? $hBl10LegacyJson['data']['channels'][0] : [];
        check(
            $hBl10Legacy['status'] === 200
                && array_key_exists('outputs', $hBl10LegacyChannel)
                && !array_key_exists('total', $hBl10LegacyJson['data'] ?? []),
            'bl10 http legacy token keeps full channels response'
        );

        $hBl10Summary = httpRequest('GET', $httpBase . '/admin/api/v1/channels?view=summary', $apiHeaders);
        $hBl10SummaryJson = json_decode($hBl10Summary['body'], true);
        $hBl10SummaryData = is_array($hBl10SummaryJson['data'] ?? null) ? $hBl10SummaryJson['data'] : [];
        $hBl10Rows = is_array($hBl10SummaryData['channels'] ?? null) ? $hBl10SummaryData['channels'] : [];
        $hBl10Names = array_map(static fn (array $r): string => (string)($r['name'] ?? ''), $hBl10Rows);
        $hBl10SortedNames = $hBl10Names;
        sort($hBl10SortedNames, SORT_STRING);
        $hBl10First = is_array($hBl10Rows[0] ?? null) ? $hBl10Rows[0] : [];
        $hBl10ExpectedKeys = ['channel_id', 'description', 'desired_state', 'enabled', 'name', 'observed_state', 'publish', 'updated_at'];
        $hBl10ActualKeys = array_keys($hBl10First);
        sort($hBl10ActualKeys);
        check(
            $hBl10Summary['status'] === 200
                && ($hBl10SummaryData['total'] ?? -1) === count($hBl10Rows)
                && ($hBl10SummaryData['limit'] ?? -1) === 50
                && ($hBl10SummaryData['offset'] ?? -1) === 0
                && $hBl10Names === $hBl10SortedNames
                && $hBl10ActualKeys === $hBl10ExpectedKeys
                && array_keys((array)($hBl10First['publish'] ?? [])) === ['status', 'url', 'urls']
                && ($hBl10First['updated_at'] === null || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string)$hBl10First['updated_at']) === 1),
            'bl10 http summary projection fields and sort',
            'keys=' . implode(',', $hBl10ActualKeys)
        );

        $hBl10Paged = httpRequest('GET', $httpBase . '/admin/api/v1/channels?view=summary&limit=2&offset=1', $apiHeaders);
        $hBl10PagedJson = json_decode($hBl10Paged['body'], true);
        $hBl10PagedRows = is_array($hBl10PagedJson['data']['channels'] ?? null) ? $hBl10PagedJson['data']['channels'] : [];
        check(
            $hBl10Paged['status'] === 200
                && ($hBl10PagedJson['data']['limit'] ?? 0) === 2
                && ($hBl10PagedJson['data']['offset'] ?? -1) === 1
                && ($hBl10PagedJson['data']['total'] ?? -1) === count($hBl10Rows)
                && count($hBl10PagedRows) === max(0, min(2, count($hBl10Rows) - 1))
                && array_column($hBl10PagedRows, 'name') === array_slice($hBl10Names, 1, 2),
            'bl10 http summary limit offset pagination'
        );

        $hBl10QNeedle = strtoupper((string)($hBl10Names[0] ?? 'demo'));
        $hBl10Q = httpRequest('GET', $httpBase . '/admin/api/v1/channels?view=summary&q=' . rawurlencode($hBl10QNeedle), $apiHeaders);
        $hBl10QJson = json_decode($hBl10Q['body'], true);
        $hBl10QRows = is_array($hBl10QJson['data']['channels'] ?? null) ? $hBl10QJson['data']['channels'] : [];
        $hBl10QOk = $hBl10QRows !== [];
        foreach ($hBl10QRows as $hBl10QRow) {
            $hBl10QHay = strtoupper((string)($hBl10QRow['name'] ?? '') . ' ' . (string)($hBl10QRow['channel_id'] ?? '') . ' ' . (string)($hBl10QRow['description'] ?? ''));
            if (!str_contains($hBl10QHay, $hBl10QNeedle)) {
                $hBl10QOk = false;
            }
        }
        check($hBl10Q['status'] === 200 && $hBl10QOk, 'bl10 http summary q filter');

        $hBl10StateNeedle = strtolower((string)($hBl10First['observed_state'] ?? 'STOPPED'));
        $hBl10ByState = httpRequest('GET', $httpBase . '/admin/api/v1/channels?view=summary&state=' . rawurlencode($hBl10StateNeedle), $apiHeaders);
        $hBl10ByStateJson = json_decode($hBl10ByState['body'], true);
        $hBl10ByStateRows = is_array($hBl10ByStateJson['data']['channels'] ?? null) ? $hBl10ByStateJson['data']['channels'] : [];
        $hBl10StateOk = $hBl10ByStateRows !== [];
        foreach ($hBl10ByStateRows as $hBl10StateRow) {
            if (($hBl10StateRow['observed_state'] ?? '') !== strtoupper($hBl10StateNeedle)) {
                $hBl10StateOk = false;
            }
        }
        check($hBl10ByState['status'] === 200 && $hBl10StateOk, 'bl10 http summary state filter');

        $hBl10PublishNeedle = (string)($hBl10First['publish']['status'] ?? '');
        $hBl10ByPublish = httpRequest('GET', $httpBase . '/admin/api/v1/channels?view=summary&publish=' . rawurlencode($hBl10PublishNeedle), $apiHeaders);
        $hBl10ByPublishJson = json_decode($hBl10ByPublish['body'], true);
        $hBl10ByPublishRows = is_array($hBl10ByPublishJson['data']['channels'] ?? null) ? $hBl10ByPublishJson['data']['channels'] : [];
        $hBl10PublishOk = $hBl10PublishNeedle !== '' && $hBl10ByPublishRows !== [];
        foreach ($hBl10ByPublishRows as $hBl10PublishRow) {
            if (((string)($hBl10PublishRow['publish']['status'] ?? '')) !== $hBl10PublishNeedle) {
                $hBl10PublishOk = false;
            }
        }
        check($hBl10ByPublish['status'] === 200 && $hBl10PublishOk, 'bl10 http summary publish filter');

        $hBl10BadQueries = ['view=full', 'view=summary&limit=0', 'view=summary&limit=201', 'view=summary&limit=abc', 'view=summary&offset=-1', 'view=summary&state=BOGUS', 'view=summary&publish=bogus'];
        $hBl10BadQueryOk = true;
        foreach ($hBl10BadQueries as $hBl10Query) {
            $hBl10BadResp = httpRequest('GET', $httpBase . '/admin/api/v1/channels?' . $hBl10Query, $apiHeaders);
            $hBl10BadJson = json_decode($hBl10BadResp['body'], true);
            if (!($hBl10BadResp['status'] === 422 && ($hBl10BadJson['code'] ?? '') === 'channels.invalid_query')) {
                $hBl10BadQueryOk = false;
            }
        }
        check($hBl10BadQueryOk, 'bl10 http summary invalid query 422');

        $hBl10CsrfHeaders = ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf];
        $hBl10Create = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys',
            $hBl10CsrfHeaders,
            (string)json_encode(['name' => 'HTTP 测试', 'scopes' => ['channels:read'], 'expires_in_days' => 0]),
            $jar
        );
        $hBl10CreateJson = json_decode($hBl10Create['body'], true);
        $hBl10Key = (string)($hBl10CreateJson['data']['key'] ?? '');
        $hBl10KeyId = (string)($hBl10CreateJson['data']['api_key']['id'] ?? '');
        check(
            $hBl10Create['status'] === 200
                && ($hBl10CreateJson['ok'] ?? false) === true
                && preg_match('/^tva_[a-f0-9]{8}_[a-f0-9]{64}$/', $hBl10Key) === 1
                && $hBl10KeyId !== ''
                && !str_contains($hBl10Create['body'], 'secret_hash'),
            'bl10 http create api key returns one-time secret',
            'status=' . $hBl10Create['status'] . ' body=' . substr($hBl10Create['body'], 0, 160)
        );

        $hBl10NoCsrf = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys',
            ['Content-Type' => 'application/json'],
            (string)json_encode(['name' => 'no-csrf']),
            $jar
        );
        check(
            $hBl10NoCsrf['status'] === 403 && str_contains($hBl10NoCsrf['body'], 'csrf_invalid'),
            'bl10 http key management requires csrf'
        );

        $hBl10LegacyManageGet = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys', $apiHeaders);
        $hBl10LegacyManagePost = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys',
            ['Content-Type' => 'application/json'] + $apiHeaders,
            (string)json_encode(['name' => 'legacy-managed'])
        );
        check(
            $hBl10LegacyManageGet['status'] === 403 && str_contains($hBl10LegacyManageGet['body'], 'forbidden')
                && $hBl10LegacyManagePost['status'] === 403,
            'bl10 http legacy token cannot manage api keys'
        );
        $hBl10AnonManage = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys');
        check($hBl10AnonManage['status'] === 401, 'bl10 http api key management requires admin session');

        $hBl10List = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys', [], null, $jar);
        $hBl10ListJson = json_decode($hBl10List['body'], true);
        $hBl10ListKeys = is_array($hBl10ListJson['data']['api_keys'] ?? null) ? $hBl10ListJson['data']['api_keys'] : [];
        $hBl10ListedIds = array_column($hBl10ListKeys, 'id');
        check(
            $hBl10List['status'] === 200
                && in_array($hBl10KeyId, $hBl10ListedIds, true)
                && str_contains($hBl10List['body'], '兼容令牌')
                && !str_contains($hBl10List['body'], $hBl10Key)
                && !str_contains($hBl10List['body'], 'secret_hash'),
            'bl10 http key list shows metadata only'
        );

        $hBl10Store = StateStore::open($httpRoot . '/var/state/transcoder.sqlite');
        $hBl10Stored = $hBl10Store->getApiKey($hBl10KeyId);
        check(
            ($hBl10Stored['secret_hash'] ?? '') === hash('sha256', $hBl10Key)
                && !str_contains((string)json_encode($hBl10Stored), $hBl10Key),
            'bl10 http db stores key hash only'
        );
        $hBl10AuditPlain = 0;
        foreach ($hBl10Store->pdo()->query("SELECT detail FROM control_audit WHERE action LIKE 'apikey.%'")->fetchAll() as $hBl10AuditRow) {
            $hBl10Detail = (string)($hBl10AuditRow['detail'] ?? '');
            if ($hBl10Key !== '' && str_contains($hBl10Detail, $hBl10Key)) {
                $hBl10AuditPlain++;
            }
        }
        $hBl10AuditActions = array_column($hBl10Store->pdo()->query("SELECT DISTINCT action FROM control_audit WHERE action LIKE 'apikey.%'")->fetchAll(), 'action');
        check(
            $hBl10AuditPlain === 0 && in_array('apikey.create', $hBl10AuditActions, true),
            'bl10 http key create audited without plaintext'
        );

        // state=PENDING 是 Supervisor::aggregate 可能写入的实际 observed_state，过滤必须接受。
        $hBl10PendingName = '';
        $hBl10PendingOrig = '';
        foreach ($hBl10Names as $hBl10Candidate) {
            $hBl10PendingStmt = $hBl10Store->pdo()->prepare('SELECT observed_state FROM channels WHERE name = :name');
            $hBl10PendingStmt->execute([':name' => $hBl10Candidate]);
            $hBl10FoundState = $hBl10PendingStmt->fetchColumn();
            $hBl10PendingStmt->closeCursor();
            if ($hBl10FoundState !== false) {
                $hBl10PendingName = $hBl10Candidate;
                $hBl10PendingOrig = (string)$hBl10FoundState;
                break;
            }
        }
        $hBl10PendingOk = false;
        if ($hBl10PendingName !== '') {
            $hBl10Store->pdo()->prepare("UPDATE channels SET observed_state = 'PENDING' WHERE name = :name")->execute([':name' => $hBl10PendingName]);
            $hBl10PendingResp = httpRequest('GET', $httpBase . '/admin/api/v1/channels?view=summary&state=pending', $apiHeaders);
            $hBl10PendingJson = json_decode($hBl10PendingResp['body'], true);
            $hBl10PendingRows = is_array($hBl10PendingJson['data']['channels'] ?? null) ? $hBl10PendingJson['data']['channels'] : [];
            $hBl10PendingOk = $hBl10PendingResp['status'] === 200
                && in_array($hBl10PendingName, array_column($hBl10PendingRows, 'name'), true);
            foreach ($hBl10PendingRows as $hBl10PendingRow) {
                if (($hBl10PendingRow['observed_state'] ?? '') !== 'PENDING') {
                    $hBl10PendingOk = false;
                }
            }
            $hBl10Store->pdo()->prepare('UPDATE channels SET observed_state = :state WHERE name = :name')->execute([':state' => $hBl10PendingOrig, ':name' => $hBl10PendingName]);
        }
        check($hBl10PendingOk, 'bl10 http state=PENDING filter');

        $hBl10Page2 = httpRequest('GET', $httpBase . '/admin/system/api', [], null, $jar);
        check(
            $hBl10Page2['status'] === 200
                && str_contains($hBl10Page2['body'], 'HTTP 测试')
                && !str_contains($hBl10Page2['body'], $hBl10Key),
            'bl10 http api page lists key name but not secret'
        );

        $hBl10KeyHeaders = ['Authorization' => 'Bearer ' . $hBl10Key];
        $hBl10KeyChannels = httpRequest('GET', $httpBase . '/admin/api/v1/channels', $hBl10KeyHeaders);
        $hBl10KeyJson = json_decode($hBl10KeyChannels['body'], true);
        $hBl10KeyData = is_array($hBl10KeyJson['data'] ?? null) ? $hBl10KeyJson['data'] : [];
        $hBl10KeyRows = is_array($hBl10KeyData['channels'] ?? null) ? $hBl10KeyData['channels'] : [];
        $hBl10KeyFirst = is_array($hBl10KeyRows[0] ?? null) ? $hBl10KeyRows[0] : [];
        $hBl10KeyFirstKeys = array_keys($hBl10KeyFirst);
        sort($hBl10KeyFirstKeys);
        check(
            $hBl10KeyChannels['status'] === 200
                && ($hBl10KeyData['total'] ?? -1) === count($hBl10KeyRows)
                && isset($hBl10KeyData['limit'], $hBl10KeyData['offset'])
                && $hBl10KeyFirstKeys === $hBl10ExpectedKeys
                && !str_contains($hBl10KeyChannels['body'], '"outputs"')
                && !str_contains($hBl10KeyChannels['body'], '"argv"'),
            'bl10 http api key gets summary projection only'
        );
        $hBl10ListUsed = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys', [], null, $jar);
        $hBl10ListUsedJson = json_decode($hBl10ListUsed['body'], true);
        $hBl10UsedAt = null;
        foreach ((array)($hBl10ListUsedJson['data']['api_keys'] ?? []) as $hBl10UsedRow) {
            if (($hBl10UsedRow['id'] ?? '') === $hBl10KeyId) {
                $hBl10UsedAt = $hBl10UsedRow['last_used_at'] ?? null;
            }
        }
        check(
            $hBl10UsedAt !== null && $hBl10UsedAt !== '',
            'bl10 http api key use updates last_used_at'
        );
        $hBl10KeyAlias = httpRequest('GET', $httpBase . '/api/v1/channels', $hBl10KeyHeaders);
        check(
            $hBl10KeyAlias['status'] === 200 && str_contains($hBl10KeyAlias['body'], '"total"'),
            'bl10 http api key works on legacy alias with summary'
        );
        $hBl10KeyForbiddenSystem = httpRequest('GET', $httpBase . '/admin/api/v1/system', $hBl10KeyHeaders);
        $hBl10KeyForbiddenWrite = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/channels',
            ['Content-Type' => 'application/json'] + $hBl10KeyHeaders,
            '{}'
        );
        check(
            $hBl10KeyForbiddenSystem['status'] === 403
                && str_contains($hBl10KeyForbiddenSystem['body'], 'forbidden')
                && $hBl10KeyForbiddenWrite['status'] === 403,
            'bl10 http api key forbidden on other endpoints'
        );
        // 有效 API Key 访问 Key 管理接口：403 forbidden（未登录/无效凭据才 401）。
        $hBl10KeyManageGet = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys', $hBl10KeyHeaders);
        $hBl10KeyManagePost = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf] + $hBl10KeyHeaders,
            '{"name":"by-key"}'
        );
        check(
            $hBl10KeyManageGet['status'] === 403 && str_contains($hBl10KeyManageGet['body'], 'forbidden')
                && $hBl10KeyManagePost['status'] === 403 && str_contains($hBl10KeyManagePost['body'], 'forbidden'),
            'bl10 http valid api key cannot manage keys 403'
        );
        $hBl10KeyHeaderAuth = httpRequest('GET', $httpBase . '/admin/api/v1/channels', ['X-API-Token' => $hBl10Key]);
        check(
            $hBl10KeyHeaderAuth['status'] === 200 && str_contains($hBl10KeyHeaderAuth['body'], '"total"'),
            'bl10 http X-API-Token header auth works'
        );
        // 预览流/预览图仅管理员会话，API Key 与兼容令牌均 403。
        $hBl10KeyPreview = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/playlist.m3u8', $hBl10KeyHeaders);
        $hBl10LegacyPreview = httpRequest('GET', $httpBase . '/admin/api/v1/channels/demo/preview/playlist.m3u8', $apiHeaders);
        check(
            $hBl10KeyPreview['status'] === 403 && str_contains($hBl10KeyPreview['body'], 'forbidden')
                && $hBl10LegacyPreview['status'] === 403,
            'bl10 http api key/legacy token denied on preview stream'
        );
        // 1.0.5：预览图清理接口同样仅管理员会话（API Key/legacy token 403）。
        $hBl10KeyCleanup = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/channels/demo/previews/cleanup',
            ['Content-Type' => 'application/json', 'X-CSRF-Token' => $apiCsrf] + $hBl10KeyHeaders,
            '{}'
        );
        $hBl10LegacyCleanup = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/channels/demo/previews/cleanup',
            ['Content-Type' => 'application/json'] + $apiHeaders,
            '{}'
        );
        check(
            $hBl10KeyCleanup['status'] === 403
                && $hBl10LegacyCleanup['status'] === 403
                && str_contains($hBl10LegacyCleanup['body'], 'forbidden'),
            '1.0.5 preview cleanup denies api key and legacy token'
        );
        $hBl10KeyHealth = httpRequest('GET', $httpBase . '/admin/api/v1/health', $hBl10KeyHeaders);
        check(in_array($hBl10KeyHealth['status'], [200, 503], true), 'bl10 http health remains public');

        $hBl10BadKey = httpRequest('GET', $httpBase . '/admin/api/v1/channels', ['Authorization' => 'Bearer tva_00000000_' . str_repeat('0', 64)]);
        $hBl10BadKeyJson = json_decode($hBl10BadKey['body'], true);
        check(
            $hBl10BadKey['status'] === 401
                && ($hBl10BadKeyJson['code'] ?? '') === 'unauthorized'
                && str_contains($hBl10BadKey['body'], '未授权：API 凭证无效、已过期或已吊销'),
            'bl10 http invalid key unified 401'
        );

        $hBl10Store->pdo()->prepare('UPDATE api_keys SET expires_at = :at WHERE id = :id')->execute([':at' => time() - 10, ':id' => $hBl10KeyId]);
        $hBl10Expired = httpRequest('GET', $httpBase . '/admin/api/v1/channels', $hBl10KeyHeaders);
        check(
            $hBl10Expired['status'] === 401 && str_contains($hBl10Expired['body'], '未授权：API 凭证无效、已过期或已吊销'),
            'bl10 http expired key 401'
        );
        $hBl10ListExpired = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys', [], null, $jar);
        $hBl10ListExpiredJson = json_decode($hBl10ListExpired['body'], true);
        $hBl10ExpiredStatus = '';
        foreach ((array)($hBl10ListExpiredJson['data']['api_keys'] ?? []) as $hBl10ListRow) {
            if (($hBl10ListRow['id'] ?? '') === $hBl10KeyId) {
                $hBl10ExpiredStatus = (string)($hBl10ListRow['status'] ?? '');
            }
        }
        check($hBl10ExpiredStatus === 'expired', 'bl10 http key list reports expired status');

        // 已过期 Key 轮换未提供新有效期 → 422，原 Key 不变；提供新有效期后成功。
        $hBl10RotateExpired = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10KeyId . '/rotate',
            $hBl10CsrfHeaders,
            '{}',
            $jar
        );
        check(
            $hBl10RotateExpired['status'] === 422
                && str_contains($hBl10RotateExpired['body'], 'apikey.expiry_invalid')
                && str_contains($hBl10RotateExpired['body'], '已过期 Key 轮换必须提供新的有效期'),
            'bl10 http rotate expired without new expiry 422',
            'status=' . $hBl10RotateExpired['status'] . ' body=' . substr($hBl10RotateExpired['body'], 0, 180)
        );
        $hBl10StillExpired = httpRequest('GET', $httpBase . '/admin/api/v1/channels', $hBl10KeyHeaders);
        check($hBl10StillExpired['status'] === 401, 'bl10 http expired key unchanged after rejected rotate');

        $hBl10Rotate = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10KeyId . '/rotate',
            $hBl10CsrfHeaders,
            (string)json_encode(['expires_in_days' => 30]),
            $jar
        );
        $hBl10RotateJson = json_decode($hBl10Rotate['body'], true);
        $hBl10NewKey = (string)($hBl10RotateJson['data']['key'] ?? '');
        check(
            $hBl10Rotate['status'] === 200
                && $hBl10KeyId !== ''
                && preg_match('/^tva_' . preg_quote($hBl10KeyId, '/') . '_[a-f0-9]{64}$/', $hBl10NewKey) === 1
                && $hBl10NewKey !== $hBl10Key,
            'bl10 http rotate returns new one-time key'
        );
        $hBl10OldAfter = httpRequest('GET', $httpBase . '/admin/api/v1/channels', $hBl10KeyHeaders);
        check($hBl10OldAfter['status'] === 401, 'bl10 http old key invalid after rotate');
        $hBl10NewHeaders = ['Authorization' => 'Bearer ' . $hBl10NewKey];
        $hBl10NewAfter = httpRequest('GET', $httpBase . '/admin/api/v1/channels', $hBl10NewHeaders);
        check($hBl10NewAfter['status'] === 200, 'bl10 http new key works after rotate');

        $hBl10Revoke = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10KeyId . '/revoke',
            $hBl10CsrfHeaders,
            '{}',
            $jar
        );
        check($hBl10Revoke['status'] === 200 && str_contains($hBl10Revoke['body'], '"revoked"'), 'bl10 http revoke key');
        $hBl10RevokedUse = httpRequest('GET', $httpBase . '/admin/api/v1/channels', $hBl10NewHeaders);
        check($hBl10RevokedUse['status'] === 401, 'bl10 http revoked key 401');
        $hBl10RotateRevoked = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10KeyId . '/rotate',
            $hBl10CsrfHeaders,
            '{}',
            $jar
        );
        check(
            $hBl10RotateRevoked['status'] === 409 && str_contains($hBl10RotateRevoked['body'], 'apikey.revoked'),
            'bl10 http rotate revoked key 409'
        );

        $hBl10Delete = httpRequest(
            'DELETE',
            $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10KeyId,
            ['X-CSRF-Token' => $apiCsrf],
            null,
            $jar
        );
        $hBl10DeleteJson = json_decode($hBl10Delete['body'], true);
        check(
            $hBl10Delete['status'] === 200 && ($hBl10DeleteJson['data']['deleted'] ?? false) === true,
            'bl10 http delete key',
            'status=' . $hBl10Delete['status'] . ' body=' . substr($hBl10Delete['body'], 0, 180)
        );
        $hBl10ListAfter = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys', [], null, $jar);
        $hBl10AfterJson = json_decode($hBl10ListAfter['body'], true);
        $hBl10AfterKeys = is_array($hBl10AfterJson['data']['api_keys'] ?? null) ? $hBl10AfterJson['data']['api_keys'] : [];
        check(
            !in_array($hBl10KeyId, array_column($hBl10AfterKeys, 'id'), true),
            'bl10 http deleted key leaves list'
        );

        $hBl10BadScope = httpRequest('POST', $httpBase . '/admin/api/v1/system/api-keys', $hBl10CsrfHeaders, (string)json_encode(['name' => 'bad', 'scopes' => ['admin']]), $jar);
        $hBl10BadName = httpRequest('POST', $httpBase . '/admin/api/v1/system/api-keys', $hBl10CsrfHeaders, (string)json_encode(['name' => '   ']), $jar);
        $hBl10BadNameLong = httpRequest('POST', $httpBase . '/admin/api/v1/system/api-keys', $hBl10CsrfHeaders, (string)json_encode(['name' => str_repeat('b', 61)]), $jar);
        $hBl10BadExpiry = httpRequest('POST', $httpBase . '/admin/api/v1/system/api-keys', $hBl10CsrfHeaders, (string)json_encode(['name' => 'bad', 'expires_in_days' => 4000]), $jar);
        check(
            $hBl10BadScope['status'] === 422 && str_contains($hBl10BadScope['body'], 'apikey.scope_invalid')
                && $hBl10BadName['status'] === 422 && str_contains($hBl10BadName['body'], 'apikey.name_invalid')
                && $hBl10BadNameLong['status'] === 422 && str_contains($hBl10BadNameLong['body'], 'apikey.name_invalid')
                && $hBl10BadExpiry['status'] === 422 && str_contains($hBl10BadExpiry['body'], 'apikey.expiry_invalid'),
            'bl10 http key validation errors'
        );

        // expires_at（Unix 秒）HTTP 参数可用于创建。
        $hBl10ExpiresAt = time() + 3600;
        $hBl10CreateAt = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys',
            $hBl10CsrfHeaders,
            (string)json_encode(['name' => '绝对到期', 'expires_at' => $hBl10ExpiresAt]),
            $jar
        );
        $hBl10CreateAtJson = json_decode($hBl10CreateAt['body'], true);
        $hBl10CreateAtId = (string)($hBl10CreateAtJson['data']['api_key']['id'] ?? '');
        check(
            $hBl10CreateAt['status'] === 200
                && ($hBl10CreateAtJson['data']['api_key']['expires_at'] ?? '') === gmdate('Y-m-d\TH:i:s\Z', $hBl10ExpiresAt)
                && $hBl10CreateAtId !== '',
            'bl10 http create key with expires_at'
        );
        if ($hBl10CreateAtId !== '') {
            httpRequest('DELETE', $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10CreateAtId, ['X-CSRF-Token' => $apiCsrf], null, $jar);
        }

        // 未过期 Key 轮换未指定有效期：保留原 expires_at（HTTP 层）。
        $hBl10Create2 = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys',
            $hBl10CsrfHeaders,
            (string)json_encode(['name' => '保留有效期', 'expires_in_days' => 30]),
            $jar
        );
        $hBl10Create2Json = json_decode($hBl10Create2['body'], true);
        $hBl10Key2 = (string)($hBl10Create2Json['data']['key'] ?? '');
        $hBl10Key2Id = (string)($hBl10Create2Json['data']['api_key']['id'] ?? '');
        $hBl10Expiry2 = $hBl10Create2Json['data']['api_key']['expires_at'] ?? null;
        $hBl10Rotate2 = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10Key2Id . '/rotate',
            $hBl10CsrfHeaders,
            '{}',
            $jar
        );
        $hBl10Rotate2Json = json_decode($hBl10Rotate2['body'], true);
        $hBl10Key2New = (string)($hBl10Rotate2Json['data']['key'] ?? '');
        $hBl10List2 = httpRequest('GET', $httpBase . '/admin/api/v1/system/api-keys', [], null, $jar);
        $hBl10List2Json = json_decode($hBl10List2['body'], true);
        $hBl10Expiry2After = null;
        foreach ((array)($hBl10List2Json['data']['api_keys'] ?? []) as $hBl10List2Row) {
            if (($hBl10List2Row['id'] ?? '') === $hBl10Key2Id) {
                $hBl10Expiry2After = $hBl10List2Row['expires_at'] ?? null;
            }
        }
        check(
            $hBl10Key2 !== '' && $hBl10Key2Id !== ''
                && $hBl10Rotate2['status'] === 200
                && $hBl10Key2New !== '' && $hBl10Key2New !== $hBl10Key2
                && $hBl10Expiry2 !== null && $hBl10Expiry2After === $hBl10Expiry2,
            'bl10 http rotate without expiry preserves expires_at'
        );
        if ($hBl10Key2Id !== '') {
            httpRequest('DELETE', $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10Key2Id, ['X-CSRF-Token' => $apiCsrf], null, $jar);
        }

        // 管理员会话读接口（读不需要 CSRF）与旧令牌其它 API 兼容保持。
        $hBl10SessionChannels = httpRequest('GET', $httpBase . '/admin/api/v1/channels?view=summary&limit=1', [], null, $jar);
        check($hBl10SessionChannels['status'] === 200 && str_contains($hBl10SessionChannels['body'], '"total"'), 'bl10 http session read with view=summary');
        $hBl10LegacyServices = httpRequest('GET', $httpBase . '/api/v1/services', $apiHeaders);
        check($hBl10LegacyServices['status'] === 200, 'bl10 http legacy token other api unaffected');
        $hBl10ApiKeyServices = httpRequest('GET', $httpBase . '/api/v1/services', $hBl10KeyHeaders);
        check($hBl10ApiKeyServices['status'] === 401, 'bl10 http revoked old key cannot access other api');

        // 有效 Key 已满 50 时，HTTP 轮换已过期 Key 并赋予新有效期必须 422，不得突破上限。
        $hBl10LimitIds = [];
        $hBl10ActiveNow = $hBl10Store->countActiveApiKeys();
        for ($hBl10i = $hBl10ActiveNow; $hBl10i < \Streaming\Kernel\ApiKey::MAX_KEYS; $hBl10i++) {
            $hBl10Fill = \Streaming\Kernel\ApiKey::issue();
            $hBl10Store->createApiKey(
                $hBl10Fill['id'], 'HTTP 填充 ' . $hBl10i, $hBl10Fill['prefix'], $hBl10Fill['hash'],
                ['channels:read'], null, 'test'
            );
            $hBl10LimitIds[] = $hBl10Fill['id'];
        }
        $hBl10LimitExpId = bin2hex(random_bytes(4));
        $hBl10LimitExp = \Streaming\Kernel\ApiKey::issue($hBl10LimitExpId);
        $hBl10Store->createApiKey(
            $hBl10LimitExpId, 'HTTP 过期上限', $hBl10LimitExp['prefix'], $hBl10LimitExp['hash'],
            ['channels:read'], time() - 60, 'test'
        );
        $hBl10LimitRotateResp = httpRequest(
            'POST',
            $httpBase . '/admin/api/v1/system/api-keys/' . $hBl10LimitExpId . '/rotate',
            $hBl10CsrfHeaders,
            (string)json_encode(['expires_in_days' => 5]),
            $jar
        );
        check(
            $hBl10LimitRotateResp['status'] === 422
                && str_contains($hBl10LimitRotateResp['body'], 'apikey.limit')
                && $hBl10Store->countActiveApiKeys() === \Streaming\Kernel\ApiKey::MAX_KEYS,
            'bl10 http rotate expired key cannot exceed limit'
        );
        $hBl10Store->deleteApiKey($hBl10LimitExpId);
        foreach ($hBl10LimitIds as $hBl10LimitId) {
            $hBl10Store->deleteApiKey($hBl10LimitId);
        }
    }

    // 阶段2：UI 对齐原型的数据与渲染。
    $runsStore = StateStore::open($tmp . '/runs-state.sqlite');
    $runsStore->upsertChannel('ui', 'transcode', 'ui-digest', true);
    $runsStore->setDesiredState('ui', 'on');
    $runsStore->upsertTask('ui:main', 'ui', 'main', 'on', 'ui-hash');
    $runId = $runsStore->startRun('ui:main', 1, 4242, 4242, 0, 'boot', 'argv-hash', $tmp . '/ui.log');
    check(str_starts_with($runId, 'run_'), 'stage2 start run');
    check(count($runsStore->listRuns('ui')) === 1, 'stage2 list runs by channel');
    check(count($runsStore->listRuns(null)) >= 1, 'stage2 list runs all');
    $runsStore->finishRun($runId, 'EXITED', 0, null);
    $runRows = $runsStore->listRuns('ui');
    check(($runRows[0]['state'] ?? '') === 'EXITED', 'stage2 run finished state');

    $profilesHtml = \Streaming\Http\View::profiles([
        'profiles' => [[
            'id' => 'h264-720', 'name' => 'H264 720p', 'version' => 1,
            'video' => ['codec' => 'libx264', 'resolution' => '1280x720', 'bitrate' => '2500k', 'fps' => '25'],
            'audio' => ['codec' => 'aac', 'bitrate' => '96k'],
            'hw' => ['mode' => 'off', 'vendor' => 'none'], 'gpuState' => 'none',
            'usedBy' => [['channel' => 'cctv1', 'output' => 'hls', 'reference' => 'h264-720@1']],
            'available' => true,
        ]],
        'gpuCount' => 0, 'total' => 1,
    ], $viewCtx);
    check(str_contains($profilesHtml, '编码参数') && str_contains($profilesHtml, 'h264-720@1'), 'stage2 profiles page render');
    check(str_contains($profilesHtml, 'nav-group') && str_contains($profilesHtml, '服务访问'), 'stage2 nav grouped');
    check(str_contains($profilesHtml, 'data-action="profile-new"') && str_contains($profilesHtml, 'profiles-init'), 'stage5 profiles page actions');
    check(str_contains($profilesHtml, 'data-action="profile-version"') && str_contains($profilesHtml, 'data-action="profile-assign"') && str_contains($profilesHtml, 'data-action="profile-delete"'), 'stage5 profiles row actions');

    $servicesHtml = \Streaming\Http\View::services([
        'services' => [[
            'id' => 'svc-cctv1-hls', 'channel' => 'cctv1', 'output' => 'hls-high', 'kind' => 'HLS',
            'mode' => 'frampp-subpath', 'path' => '/live/cctv1', 'url' => '/live/cctv1/playlist.m3u8',
            'access' => 'intranet', 'status' => 'active',
        ]],
        'total' => 1, 'active' => 1, 'ports' => 0, 'errors' => 0,
    ], $viewCtx);
    check(str_contains($servicesHtml, '服务访问') && str_contains($servicesHtml, '/live/cctv1/playlist.m3u8'), 'stage2 services page render');

    $detailData = [
        'name' => 'ui', 'tab' => 'runs', 'channel' => ['desired_state' => 'on', 'observed_state' => 'RUNNING', 'type' => 'transcode'],
        'config' => ['exists' => true, 'raw' => '', 'digest' => 'd'], 'tasks' => [], 'events' => [],
        'runs' => $runRows, 'sources' => [], 'outputs' => [], 'logs' => [], 'previews' => [],
        'playlist' => ['available' => false], 'plan' => null, 'plan_error' => '',
    ];
    foreach (['sources', 'transcode', 'outputs', 'runs', 'logs', 'preview', 'events'] as $tabName) {
        $detailData['tab'] = $tabName;
        $html = \Streaming\Http\View::channelDetail($detailData, $viewCtx);
        check(str_contains($html, '?tab=' . $tabName), 'stage2 tab link ' . $tabName);
    }
    $detailData['tab'] = 'runs';
    check(str_contains(\Streaming\Http\View::channelDetail($detailData, $viewCtx), 'run_'), 'stage2 runs tab content');

    // 正式系统文案：可见区域不出现内部状态/实现说明与技术栈（T4-30/T4-50 回归）。
    $internalPhrases = [
        '意图与事实', 'desired', 'observed', '对账', 'SQLite', 'task_events', 'dry-run', 'tvlist', 'reconcile',
        'PHP', 'ffmpeg', 'ffprobe', 'Caddy', 'FrankenPHP', 'X-Powered-By',
    ];
    $dashboardHtml = \Streaming\Http\View::dashboard([
        'stats' => ['total' => 1, 'running' => 1, 'degraded' => 0, 'failed' => 0, 'stopped' => 0, 'tasks_running' => 1, 'tasks_total' => 1],
        'channels' => [['name' => 'cctv1', 'type' => 'transcode', 'observed' => 'RUNNING', 'desired' => 'on', 'source' => 'rtsp://x', 'outputs' => []]],
        'events' => [], 'alerts' => [],
    ], $viewCtx);
    $channelsHtml = \Streaming\Http\View::channels([
        'channels' => [['name' => 'cctv1', 'type' => 'transcode', 'observed' => 'RUNNING', 'desired' => 'on', 'source' => 'rtsp://x', 'outputs' => []]],
    ], $viewCtx);
    $detailAll = $detailData;
    $detailAll['tab'] = 'overview';
    $detailHtml = \Streaming\Http\View::channelDetail($detailAll, $viewCtx);
    $systemHtml = \Streaming\Http\View::system([
        'state' => ['channels' => 1, 'tasks' => 2, 'integrity' => 'ok', 'path' => '/opt/x.sqlite'],
        'capabilities' => ['available' => true, 'version' => '1', 'encoders' => 1, 'filters' => 1, 'protocols' => 1, 'muxers' => 1],
        'runtime' => ['tick_ms' => 1000, 'max_spawn_per_cycle' => 3, 'log_keep_days' => 7, 'log_max_bytes_per_channel' => 524288000],
        'paths' => [], 'listen' => 'unix:///tmp/x.sock', 'lease' => null,
    ], $viewCtx);
    foreach (['dashboard' => $dashboardHtml, 'channels' => $channelsHtml, 'detail' => $detailHtml, 'system' => $systemHtml] as $pageName => $pageHtml) {
        $found = [];
        foreach ($internalPhrases as $phrase) {
            if (str_contains($pageHtml, $phrase)) {
                $found[] = $phrase;
            }
        }
        check($found === [], 't430 no internal copy: ' . $pageName, implode(',', $found));
    }
    check(str_contains($dashboardHtml, '运行中') && !str_contains($dashboardHtml, '意图与事实'), 't430 running label clean');

    // T4-27：列表质量列 + 详情健康/日志页质量与故障快照。
    $qualityChannelsHtml = \Streaming\Http\View::channels([
        'channels' => [[
            'name' => 'qch', 'type' => 'transcode', 'observed' => 'RUNNING', 'desired' => 'on',
            'source' => 'rtsp://x', 'outputs' => [],
            'quality' => ['state' => 'warn', 'metric' => 'segment-lag', 'value' => 4.2, 'threshold' => 2.0, 'factor' => 2.1],
        ]],
    ], $viewCtx);
    check(
        str_contains($qualityChannelsHtml, '<th>质量</th>')
        && str_contains($qualityChannelsHtml, '2.10×')
        && str_contains($qualityChannelsHtml, '切片滞后'),
        't427 channels quality column'
    );

    $qualityDetail = $detailData;
    $qualityDetail['tab'] = 'health';
    $qualityDetail['quality_eval'] = ['state' => 'bad', 'metric' => 'segment-lag', 'value' => 4.2, 'threshold' => 2.0, 'factor' => 2.1];
    $qualityDetail['quality_metric_samples'] = [['factor' => 1.2], ['factor' => 2.1]];
    $healthHtml = \Streaming\Http\View::channelDetail($qualityDetail, $viewCtx);
    check(str_contains($healthHtml, '输出质量') && str_contains($healthHtml, '2.10×'), 't427 health quality card');

    $logsDetail = $detailData;
    $logsDetail['tab'] = 'logs';
    $logsDetail['incidents'] = [[
        'id' => 7, 'reason' => 'task.exited', 'created_at' => time(), 'log_path' => '/tmp/x.log',
        'bytes' => 10, 'head' => 'head', 'tail' => 'tail', 'exit_code' => 1, 'exit_signal' => null,
    ]];
    $logsHtml = \Streaming\Http\View::channelDetail($logsDetail, $viewCtx);
    check(
        str_contains($logsHtml, '故障快照') && str_contains($logsHtml, '/api/v1/incidents/7/download'),
        't429 logs tab incident snapshot'
    );

    // T4-50：错误文案去掉内部路径与技术栈名称。
    $sanitized = \Streaming\Http\View::publicMessage('/opt/tva-run/x/transcoder.sock 连接失败，ffmpeg 与 SQLite 不可用');
    check(
        !str_contains($sanitized, '/opt/')
        && !str_contains($sanitized, 'ffmpeg')
        && !str_contains($sanitized, 'SQLite')
        && str_contains($sanitized, '连接失败'),
        't450 error message sanitized'
    );

    // 插件门禁机制（core 只验证机制；商用授权门禁在 premium 套件里验证）。
    $gateStub = new class (['state' => 'MISSING', 'valid' => false]) implements \Streaming\Contract\RequestMiddlewareInterface, \Streaming\Contract\ActionMiddlewareInterface {
        /** @param array<string,mixed> $license */
        public function __construct(private array $license) {}
        public function handle(string $method, string $path): ?array
        {
            if (($this->license['valid'] ?? false) === true || $path === '/api/v1/health'
                || str_starts_with($path, '/admin/signin') || str_starts_with($path, '/admin/license')
                || str_starts_with($path, '/assets/')) {
                return null;
            }
            if (str_starts_with($path, '/api/')) {
                return ['status' => 403, 'headers' => ['Content-Type' => 'application/json'], 'body' => (string)json_encode(['ok' => false, 'code' => 'license.required'])];
            }
            return ['status' => 302, 'headers' => ['Location' => '/admin/license']];
        }
        public function beforeAction(string $action, array $payload): ?array
        {
            if (($this->license['valid'] ?? false) === true) {
                return null;
            }
            return in_array($action, ['start', 'restart', 'config.save'], true)
                ? ['ok' => false, 'code' => 'license.required', 'status' => 403, 'message' => '系统未授权']
                : null;
        }
    };
    $gateRegistry = \Streaming\Kernel\ExtensionRegistry::fromProviders([$gateStub]);
    check(count($gateRegistry->middlewares()) === 1 && count($gateRegistry->actionMiddlewares()) === 1, 't471 extension registry loads middleware');
    check(($gateStub->handle('GET', '/admin/channels')['headers']['Location'] ?? '') === '/admin/license', 't471 unlicensed web redirects to activation');
    check(($gateStub->handle('GET', '/api/v1/channels')['status'] ?? 0) === 403, 't471 unlicensed api returns 403');
    check($gateStub->handle('GET', '/api/v1/health') === null, 't471 health endpoint exempt');
    check(($gateStub->beforeAction('start', [])['code'] ?? '') === 'license.required', 't471 control start blocked');
    check($gateStub->beforeAction('stop', []) === null, 't471 stop still allowed');
    check($gateRegistry->actions() === [], 't471 no plugin actions registered');
    check($gateRegistry->pages() === [], 't471 no plugin pages registered');
    // 社区形态断言：无插件时注册表为空、无插件页面/健康字段、未注册动作返回 unknown_action。
    $communityRegistry = \Streaming\Kernel\ExtensionRegistry::fromProviders([]);
    check($communityRegistry->pages() === [] && $communityRegistry->health() === [] && $communityRegistry->doctorLines() === [], 'community no plugin surface');
    $communityUnknown = $server->handle(['request_id' => 'req-community-unknown', 'actor' => 'test', 'action' => 'license.activate', 'payload' => []]);
    check(($communityUnknown['code'] ?? '') === 'unknown_action', 'community license.activate -> unknown_action');
    // 1.0.0：核心能力在社区版全部开放，不再有商用能力目录与置灰（能力目录与 provider 接口已移除）。
    $capFreeCtx = ['csrf' => 'c', 'user' => 'admin', 'online' => true];
    $capFreeSamples = [
        'channels' => \Streaming\Http\View::channels([
            'channels' => [['name' => 'cctv1', 'type' => 'transcode', 'observed' => 'RUNNING', 'desired' => 'on', 'source' => 'rtsp://x', 'outputs' => []]],
        ], $capFreeCtx),
        'edit' => \Streaming\Http\View::editChannel('cctv1', [
            'raw' => "#type transcode\n#enabled true\n#inputs.0.url rtsp://x\n", 'digest' => 'd',
        ], $capFreeCtx),
        'services' => \Streaming\Http\View::services([
            'services' => [], 'total' => 0, 'active' => 0, 'ports' => 0, 'errors' => 0,
        ], $capFreeCtx),
        'system' => \Streaming\Http\View::system([
            'state' => ['channels' => 0, 'tasks' => 0, 'integrity' => 'ok', 'path' => '/tmp/x.sqlite'],
            'capabilities' => ['available' => true, 'version' => '1', 'encoders' => 1, 'filters' => 1, 'protocols' => 1, 'muxers' => 1],
            'runtime' => ['tick_ms' => 1000, 'max_spawn_per_cycle' => 3, 'log_keep_days' => 7, 'log_max_bytes_per_channel' => 524288000],
            'paths' => [], 'listen' => 'unix:///tmp/x.sock', 'lease' => null,
        ], $capFreeCtx),
    ];
    foreach ($capFreeSamples as $capFreeName => $capFreeHtml) {
        check(
            !str_contains($capFreeHtml, 'data-caps')
                && !str_contains($capFreeHtml, 'data-cap=')
                && !str_contains($capFreeHtml, '商用版')
                && !str_contains($capFreeHtml, '商用能力')
                && !str_contains($capFreeHtml, '无需额外插件解锁')
                && !str_contains($capFreeHtml, '插件解锁')
                && !str_contains($capFreeHtml, 'href="/plugins"'),
            'community no capability gating: ' . $capFreeName
        );
    }
    check(
        str_contains($capFreeSamples['channels'], 'href="/profiles"')
            && str_contains($capFreeSamples['channels'], '批量切换版本'),
        'batch switch entry links to profiles'
    );
    $capFreeVersion = trim((string)file_get_contents($root . '/VERSION'));
    check(
        str_contains($capFreeSamples['system'], '<h3 class="card-title">版本</h3>')
            && str_contains($capFreeSamples['system'], '版本 ' . $capFreeVersion)
            && !str_contains($capFreeSamples['system'], '版本与能力')
            && !str_contains($capFreeSamples['system'], '核心功能全部开放')
            && !str_contains($capFreeSamples['system'], '无需额外插件解锁')
            && !str_contains($capFreeSamples['system'], '社区版')
            && !str_contains($capFreeSamples['system'], '企业版')
            && !str_contains($capFreeSamples['system'], '商用版')
            && !str_contains($capFreeSamples['system'], '商用能力'),
        'system version card is neutral version only'
    );
    check(!class_exists(\Streaming\Kernel\CapabilityCatalog::class) && !interface_exists(\Streaming\Contract\CapabilityProviderInterface::class), 'capability catalog and provider interface removed');
    // T6-07：事件保留期按发行形态派生（社区 7 天 / 商用 30 天），质量样本两版均 7 天。
    $oldEdition = getenv('TVA_EDITION');
    putenv('TVA_EDITION=community');
    check(\Streaming\Kernel\Edition::eventRetentionSeconds() === 604800, 'community event retention is 7 days');
    putenv('TVA_EDITION=enterprise');
    check(\Streaming\Kernel\Edition::eventRetentionSeconds() === 2592000, 'enterprise event retention is 30 days');
    check(\Streaming\Kernel\Edition::qualityRetentionSeconds() === 604800, 'quality retention is 7 days in both editions');
    if ($oldEdition === false) { putenv('TVA_EDITION'); } else { putenv('TVA_EDITION=' . $oldEdition); }
    // 插件包安装器（签名/清单/路径/兼容性）
    $plugRoot = $tmp . '/plugroot';
    @mkdir($plugRoot . '/plugins', 0700, true);
    // 测试密钥对运行时生成（RSA-2048）：仓库里不存放任何私钥，避免被误判为泄露密钥；
    // 与生产插件签名密钥无关（生产公钥内置在 PluginTrust::PUBLIC_KEY_PEM）。
    $testKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $testDetails = $testKey !== false ? openssl_pkey_get_details($testKey) : false;
    $testPub = is_array($testDetails) ? (string)($testDetails['key'] ?? '') : '';
    if ($testKey === false || $testPub === '') {
        // 生成不了密钥（例如缺 openssl 配置的 PHP）：显式跳过签名相关用例，不静默通过。
        echo "SKIP  plugin signature tests (openssl keypair unavailable)\n";
    } else {
    check(true, 'plugin test keypair generated');
    $forceTrust = null;
    $makePkg = static function (array $manifest, $key, string $outFile, ?string $sigOverride = null): void {
        $raw = json_encode($manifest, JSON_UNESCAPED_SLASHES) . "\n";
        $sig = '';
        openssl_sign($raw, $sig, $key, OPENSSL_ALGO_SHA256);
        $tarFile = $outFile . '.tar.gz';
        @unlink($tarFile);
        $tar = new PharData($tarFile);
        $tar->addFromString('manifest.json', $raw);
        $tar->addFromString('manifest.sig', $sigOverride ?? base64_encode($sig) . "\n");
        $tar->addFromString('plugin.php', "<?php return ['name'=>'testplug','version'=>'1.0.0','apiVersion'=>1,'coreVersion'=>'>=0.0.0','providers'=>[]];\n");
        unset($tar);
        @rename($tarFile, $outFile);
    };
    $pluginRaw = "<?php return ['name'=>'testplug','version'=>'1.0.0','apiVersion'=>1,'coreVersion'=>'>=0.0.0','providers'=>[]];\n";
    $goodPkg = $tmp . '/testplug.tpkg';
    $makePkg(['name' => 'testplug', 'version' => '1.0.0', 'apiVersion' => 1, 'coreVersion' => '>=0.0.0', 'files' => ['plugin.php' => hash('sha256', $pluginRaw)]], $testKey, $goodPkg);
    $installer = new \Streaming\Kernel\PluginInstaller($plugRoot, new \Streaming\Kernel\PluginTrust($testPub));
    $installResult = $installer->install($goodPkg);
    check(($installResult['ok'] ?? false) === true && ($installResult['name'] ?? '') === 'testplug', 'plugin install ok', (string)($installResult['message'] ?? ''));
    check(is_file($plugRoot . '/plugins/testplug/plugin.php'), 'plugin installed to plugins dir');
    $listed = $installer->listPlugins();
    check(count($listed) === 1 && $listed[0]['name'] === 'testplug', 'plugin list shows installed');
    $removed = $installer->remove('testplug');
    check(($removed['ok'] ?? false) === true && !is_dir($plugRoot . '/plugins/testplug'), 'plugin remove moves to backup');
    // 篡改文件：清单哈希与实际内容不一致
    $badPkg = $tmp . '/bad.tpkg';
    $makePkg(['name' => 'badtamper', 'version' => '1.0.0', 'apiVersion' => 1, 'coreVersion' => '>=0.0.0', 'files' => ['plugin.php' => str_repeat('a', 64)]], $testKey, $badPkg);
    $tampered = $installer->install($badPkg);
    check(($tampered['ok'] ?? true) === false && ($tampered['code'] ?? '') === 'hash_mismatch', 'plugin tampered file rejected');
    // 伪造签名
    $forgedPkg = $tmp . '/forged.tpkg';
    $makePkg(['name' => 'forged', 'version' => '1.0.0', 'apiVersion' => 1, 'coreVersion' => '>=0.0.0', 'files' => ['plugin.php' => hash('sha256', $pluginRaw)]], $testKey, $forgedPkg, base64_encode('bogus') . "\n");
    $forged = $installer->install($forgedPkg);
    check(($forged['ok'] ?? true) === false && ($forged['code'] ?? '') === 'signature_invalid', 'plugin forged signature rejected');
    // 缺 manifest（只有 plugin.php）
    $noManifest = $tmp . '/nomanifest.tpkg';
    $tarFile = $noManifest . '.tar.gz';
    @unlink($tarFile);
    $tar = new PharData($tarFile);
    $tar->addFromString('plugin.php', $pluginRaw);
    unset($tar);
    @rename($tarFile, $noManifest);
    $missing = $installer->install($noManifest);
    check(($missing['ok'] ?? true) === false && ($missing['code'] ?? '') === 'manifest_missing', 'plugin missing manifest rejected');
    // 名称路径穿越
    $evilPkg = $tmp . '/evil.tpkg';
    $makePkg(['name' => '../evil', 'version' => '1.0.0', 'apiVersion' => 1, 'coreVersion' => '>=0.0.0', 'files' => ['plugin.php' => hash('sha256', $pluginRaw)]], $testKey, $evilPkg);
    $evil = $installer->install($evilPkg);
    check(($evil['ok'] ?? true) === false && ($evil['code'] ?? '') === 'name_invalid', 'plugin path traversal name rejected');
    // apiVersion 不兼容
    $apiPkg = $tmp . '/api.tpkg';
    $makePkg(['name' => 'apibad', 'version' => '1.0.0', 'apiVersion' => 99, 'coreVersion' => '>=0.0.0', 'files' => ['plugin.php' => hash('sha256', $pluginRaw)]], $testKey, $apiPkg);
    $api = $installer->install($apiPkg);
    check(($api['ok'] ?? true) === false && ($api['code'] ?? '') === 'api_incompatible', 'plugin api version rejected');
    check(!is_dir($plugRoot . '/plugins/testplug'), 'failed installs leave no plugin dir');
    }
    // FIX-6：页面 head 带 data: favicon，避免浏览器请求 /favicon.ico 产生 404。
    $loginHtml = \Streaming\Http\View::login();
    check(str_contains($loginHtml, 'rel="icon"') && str_contains($loginHtml, 'data:,'), 'favicon link present');
    // FIX：升级必须同步替换 install/（否则升级后仍是旧安装脚本），且脚本自拷贝后执行。
    $upgradeSh = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/upgrade.sh');
    check(
        // 2026-12-31：HEAD 的 shared/install 已纳入 recorder 的 templates（b7671e4），断言同步为含 templates 的目录清单。
        str_contains($upgradeSh, 'CODE_DIRS="bin src public shared templates plugins install"'),
        'upgrade manages install dir'
    );
    check(str_contains($upgradeSh, 'TVA_UPGRADE_SELF'), 'upgrade self-copies before replacing install');

    // 全新安装同样把 install/ 部署到前缀（与升级行为一致，前缀内可直接排障/卸载服务）。
    $installSh = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/install.sh');
    check(str_contains($installSh, 'for d in bin src public config templates install'), 'install deploys install dir');
    // 许可与归属文件必须随安装/升级部署到前缀（Apache 2.0 §4(a)/§4(d)）。
    check(
        str_contains($installSh, 'for f in LICENSE NOTICE'),
        'install deploys LICENSE and NOTICE'
    );
    check(
        str_contains($upgradeSh, 'for f in LICENSE NOTICE'),
        'upgrade refreshes LICENSE and NOTICE'
    );

    // W41：共享安装脚本支持第二个子系统 live-recorder。
    check(
        str_contains($installSh, 'infer_from_manifest') && str_contains($installSh, 'infer_from_dirname'),
        'w41 subsystem inference from manifest and dirname'
    );
    check(
        str_contains($installSh, 'live-recorder) default_port=18300')
            || str_contains($installSh, 'live-recorder|recorder) default_port=18300'),
        'w41 recorder default port 18300'
    );
    check(
        !preg_match('/SUBSYSTEM="live-transcoder"/', $installSh),
        'w41 no silent fallback to live-transcoder'
    );
    check(
        str_contains($installSh, '无法推断子系统') && str_contains($installSh, '--subsystem <子系统名>'),
        'w41 inference failure asks for --subsystem'
    );
    $serviceSh = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/install-service.sh');
    check(
        str_contains($serviceSh, 'live-recorder) EXEC_REL="bin/recorderd"'),
        'w41 service exec per subsystem'
    );
    check(
        str_contains($serviceSh, '启动程序不存在或不可执行') && str_contains($serviceSh, '--exec'),
        'w41 service missing binary clear error'
    );
    $siteSh = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/install-site.sh');
    $envSh = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/check-env.sh');
    check(
        str_contains($siteSh, 'live-recorder|recorder) PORT=18300')
            && str_contains($envSh, 'live-recorder|recorder)')
            && str_contains($envSh, 'PORT_BASE=18300'),
        'w41 site and check-env know recorder port range'
    );
    $verifySh = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/verify.sh');
    check(
        str_contains($verifySh, 'bin/recorderctl') && str_contains($verifySh, 'CLI_REL_SET'),
        'w41 verify detects subsystem CLI'
    );
    // 录制子系统：verify CLI 候选含 bin/tvarec，init-dirs 创建 var/recordings。
    check(str_contains($verifySh, 'bin/tvarec'), 'verify CLI candidates include tvarec');
    $initDirsSh = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/init-dirs.sh');
    check(str_contains($initDirsSh, 'var/recordings'), 'init-dirs creates var/recordings for recorder');

    // W115：frampp PHP CLI（frankenphp php-cli）register_argc_argv=Off，`php -r` 里没有 $argv；
    // 安装/验收/升级脚本的 SQLite 与端口探针改用环境变量传参，显式端口段优先，dry-run 不得报安装成功。
    check(
        !preg_match('/\$argv\s*\[/', $envSh) && str_contains($envSh, 'TVA_PROBE_DB'),
        'w115 check-env sqlite probe uses env not $argv'
    );
    check(
        str_contains($envSh, 'PORT_BASE_SET=1') && str_contains($envSh, 'PORT_END_SET=1')
            && str_contains($envSh, '[ "$PORT_BASE_SET" -eq 1 ] || PORT_BASE=18100')
            && str_contains($envSh, '[ "$PORT_END_SET" -eq 1 ] || PORT_END=18199'),
        'w115 check-env honors explicit port range'
    );
    check(
        !preg_match('/\$argv\s*\[/', $verifySh) && str_contains($verifySh, 'TVA_PROBE_DB')
            && str_contains($verifySh, 'TVA_PROBE_PORT'),
        'w115 verify sqlite/port probes use env not $argv'
    );
    check(
        !preg_match('/\$argv\s*\[/', $upgradeSh) && str_contains($upgradeSh, 'TVA_PROBE_DB')
            && str_contains($upgradeSh, 'TVA_PROBE_DST'),
        'w115 upgrade backup/integrity probes use env not $argv'
    );
    check(
        str_contains($installSh, '[DRY-RUN]') && str_contains($installSh, '试运行结束（--dry-run）')
            && strpos($installSh, 'if [ "$DRY" -eq 1 ]; then')
                < strpos($installSh, 'echo "安装完成：PASS，FAIL=0"'),
        'w115 install dry-run does not claim installation success'
    );
    if (DIRECTORY_SEPARATOR === '/') {
        // 真实执行 check-env / verify：用 php-cli 包装器（frankenphp 需 php-cli 子命令）验证探针。
        $w115Php = phpCliBinary();
        $w115Wrap = $tmp . '/w115-php';
        if (preg_match('/^php(\d+(\.\d+)*)?$/', strtolower(basename($w115Php))) === 1) {
            file_put_contents($w115Wrap, "#!/bin/sh\nexec '" . $w115Php . "' \"\$@\"\n");
        } else {
            file_put_contents($w115Wrap, "#!/bin/sh\nexec '" . $w115Php . "' php-cli \"\$@\"\n");
        }
        chmod($w115Wrap, 0755);
        $w115Bin = $tmp . '/w115-bin';
        @mkdir($w115Bin, 0700, true);
        file_put_contents($w115Bin . '/ss', "#!/bin/sh\nexit 0\n");
        chmod($w115Bin . '/ss', 0755);
        $w115EnvOut = [];
        @exec('env PATH=' . escapeshellarg($w115Bin . ':' . (string)getenv('PATH'))
            . ' bash ' . escapeshellarg(dirname(__DIR__, 2) . '/shared/install/check-env.sh')
            . ' --subsystem live-transcoder --php ' . escapeshellarg($w115Wrap)
            . ' --port-base 18700 --port-end 18799 --json 2>/dev/null', $w115EnvOut, $w115EnvRc);
        $w115EnvJson = json_decode(implode("\n", $w115EnvOut), true);
        $w115EnvRes = [];
        foreach ((array)($w115EnvJson['results'] ?? []) as $w115Row) {
            $w115EnvRes[(string)($w115Row['key'] ?? '')] = $w115Row;
        }
        check(
            ($w115EnvRes['sqlite']['level'] ?? '') === 'PASS',
            'w115 check-env sqlite probe passes with php-cli',
            implode(' ', $w115EnvOut)
        );
        check(
            ($w115EnvRes['ports']['level'] ?? '') === 'PASS'
                && str_contains((string)($w115EnvRes['ports']['message'] ?? ''), '18700-18799'),
            'w115 check-env explicit port range takes effect',
            implode(' ', $w115EnvOut)
        );
        $w115Prefix = $tmp . '/w115prefix';
        @mkdir($w115Prefix . '/var/state', 0700, true);
        @mkdir($w115Prefix . '/var/log', 0700, true);
        @mkdir($w115Prefix . '/bin', 0700, true);
        file_put_contents($w115Prefix . '/bin/tvatask', "<?php\necho \"用法: tvatask <command>\\n\";\n");
        chmod($w115Prefix . '/bin/tvatask', 0755);
        $w115Port = freePort();
        $w115VerifyOut = [];
        @exec('env TVA_PHP=' . escapeshellarg($w115Wrap)
            . ' bash ' . escapeshellarg(dirname(__DIR__, 2) . '/shared/install/verify.sh')
            . ' --subsystem live-transcoder --prefix ' . escapeshellarg($w115Prefix)
            . ' --port ' . $w115Port . ' --php ' . escapeshellarg($w115Wrap)
            . ' --json 2>/dev/null', $w115VerifyOut, $w115VerifyRc);
        $w115VerifyJson = json_decode(implode("\n", $w115VerifyOut), true);
        $w115VerifyRes = [];
        foreach ((array)($w115VerifyJson['results'] ?? []) as $w115Row) {
            $w115VerifyRes[(string)($w115Row['key'] ?? '')] = $w115Row;
        }
        check(
            ($w115VerifyRes['sqlite']['level'] ?? '') === 'PASS'
                && ($w115VerifyRes['port']['level'] ?? '') === 'PASS',
            'w115 verify sqlite/port probes pass with php-cli',
            implode(' ', $w115VerifyOut)
        );
        // 真实执行 install.sh --dry-run：不写前缀、不报“安装完成：PASS”。
        $w115DryPrefix = $tmp . '/w115-dry';
        $w115DryOut = [];
        @exec('env -u FRAMPP_HOME -u TVA_PHP bash '
            . escapeshellarg(dirname(__DIR__, 2) . '/shared/install/install.sh')
            . ' --dry-run --subsystem live-transcoder --prefix ' . escapeshellarg($w115DryPrefix)
            . ' --no-site --supervisor none 2>&1', $w115DryOut, $w115DryRc);
        $w115DryText = implode("\n", $w115DryOut);
        check(
            $w115DryRc === 0 && str_contains($w115DryText, '试运行')
                && !str_contains($w115DryText, '安装完成：PASS')
                && !is_dir($w115DryPrefix),
            'w115 install --dry-run reports no verification and writes nothing',
            $w115DryText
        );
    }

    // W45：upgrade.sh 支持多子系统（状态库 / 配置目录与扩展名 / 未知子系统不默认 transcoder）。
    $upgradeSh2 = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/upgrade.sh');
    check(
        str_contains($upgradeSh2, 'live-transcoder)')
            && str_contains($upgradeSh2, 'STATE_DB_NAME="transcoder.sqlite"')
            && str_contains($upgradeSh2, 'STATE_DB_NAME="recorder.sqlite"'),
        'w45 upgrade maps state db per subsystem'
    );
    check(
        str_contains($upgradeSh2, '--state-db') && str_contains($upgradeSh2, 'STATE_DB_ARG'),
        'w45 upgrade supports --state-db override'
    );
    check(
        str_contains($upgradeSh2, '无法确定状态库') && str_contains($upgradeSh2, '多个 *.sqlite'),
        'w45 unknown subsystem never defaults to transcoder'
    );
    check(
        str_contains($upgradeSh2, 'CFG_DIR="config/tvlist"') && str_contains($upgradeSh2, 'CFG_EXT=".tvlist"')
            && str_contains($upgradeSh2, 'CFG_DIR="config/rec"') && str_contains($upgradeSh2, 'CFG_EXT=".rclist"'),
        'w45 upgrade maps config dir and extension'
    );
    check(
        str_contains($upgradeSh2, 'src="$tmp/$CFG_DIR/$RESTORE_CHANNEL$CFG_EXT"')
            && str_contains($upgradeSh2, 'mkdir -p "$PREFIX/$CFG_DIR"'),
        'w45 restore-channel uses subsystem config layout'
    );
    check(
        str_contains($upgradeSh2, 'SKIP 迁移') && str_contains($upgradeSh2, 'SKIP doctor'),
        'w45 smoke/migrate skip explicitly without cli'
    );

    // W52：upgrade.sh 不能把“无站点安装”误判成服务不健康（健康检查按站点状态降级为 SKIP）。
    $upgradeSh3 = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/upgrade.sh');
    check(
        str_contains($upgradeSh3, '--skip-health') && str_contains($upgradeSh3, 'SKIP_HEALTH=1'),
        'w52 upgrade supports --skip-health'
    );
    check(
        str_contains($upgradeSh3, '--health-timeout') && str_contains($upgradeSh3, 'HEALTH_WAIT')
            && str_contains($upgradeSh3, 'seq 1 "$HEALTH_WAIT"'),
        'w52 health timeout configurable'
    );
    check(
        str_contains($upgradeSh3, 'site_detect') && str_contains($upgradeSh3, 'port_listening')
            && str_contains($upgradeSh3, 'SITE_MODE="configured"') && str_contains($upgradeSh3, 'SITE_MODE="none"'),
        'w52 site detection by fragment and listening port'
    );
    check(
        str_contains($upgradeSh3, 'grep -Fq "$PREFIX"') && str_contains($upgradeSh3, 'caddy.d')
            && str_contains($upgradeSh3, '--caddy-dir'),
        'w52 site fragment must reference the prefix'
    );
    check(
        str_contains($upgradeSh3, 'add WARN health "SKIP 健康检查') && str_contains($upgradeSh3, 'health_will_skip'),
        'w52 no-site health step is SKIP not FAIL'
    );
    check(
        str_contains($upgradeSh3, 'add WARN health-plan "本次升级不会做健康检查'),
        'w52 --check reports health will be skipped'
    );
    check(
        str_contains($upgradeSh3, 'run_health && add PASS health "健康接口 200"'),
        'w52 site path still runs health check'
    );
    $w52SkipAt = strpos($upgradeSh3, 'SKIP 健康检查');
    $w52RollbackAt = strpos($upgradeSh3, '== 自动回滚 ==');
    check(
        $w52SkipAt !== false && $w52RollbackAt !== false && $w52SkipAt < $w52RollbackAt,
        'w52 health skip happens before the rollback decision'
    );

    // W58：遗留隔离恢复 —— 迁移补熔断窗口 + 显式 task.retry（restart 不清隔离）。
    $w58Store = StateStore::open($tmp . '/w58.sqlite');
    $w58Store->upsertChannel('aec', 'transcode', 'd', true);
    $w58Store->upsertTask('aec:main', 'aec', 'main', 'on', 'h');
    $w58Store->updateTask('aec:main', ['state' => 'QUARANTINED', 'attempts' => 5, 'next_attempt_at' => null]);
    $w58Store->setObservedState('aec', 'QUARANTINED');
    $w58Reopened = StateStore::open($tmp . '/w58.sqlite');
    $w58Row = $w58Reopened->getTask('aec:main');
    check(
        (int)($w58Row['next_attempt_at'] ?? 0) > time(),
        'w58 migration backfills quarantine window',
        'next=' . (string)($w58Row['next_attempt_at'] ?? 'null')
    );
    check(
        in_array('task.quarantine.backfill', array_column($w58Reopened->listEvents('aec', 20), 'kind'), true),
        'w58 migration records backfill event'
    );
    $w58Before = (int)($w58Reopened->getTask('aec:main')['next_attempt_at'] ?? 0);
    $w58Again = StateStore::open($tmp . '/w58.sqlite');
    check(
        (int)($w58Again->getTask('aec:main')['next_attempt_at'] ?? 0) === $w58Before,
        'w58 backfill runs once'
    );

    // 控制面/CLI/API/UI 的入口都在。
    $w58Task = (string)@file_get_contents($root . '/bin/tvatask');
    check(
        str_contains($w58Task, "case 'retry'") && str_contains($w58Task, "'task.retry'"),
        'w58 cli exposes retry'
    );
    $w58Http = (string)@file_get_contents($root . '/src/Http/HttpKernel.php');
    check(
        str_contains($w58Http, 'restart|retry') && str_contains($w58Http, "'task.retry'"),
        'w58 api exposes retry action'
    );
    $w58View = (string)@file_get_contents($root . '/src/Http/View.php');
    check(str_contains($w58View, 'data-action="retry"'), 'w58 ui shows retry button');
    $w58Js = (string)@file_get_contents($root . '/public/assets/app.js');
    check(str_contains($w58Js, 'action === "retry"'), 'w58 ui wires retry action');
    // W71：服务访问页“一键发布”处理器里有 await，所在 click 监听必须是 async，否则整份 app.js 语法错误、页面按钮全失效。
    $w71PublishAt = strpos($w58Js, 'action === "publish-publish"');
    $w71ListenerAt = $w71PublishAt === false ? false : strrpos(substr($w58Js, 0, $w71PublishAt), 'addEventListener("click", ');
    $w71ListenerHead = $w71ListenerAt === false ? '' : substr($w58Js, $w71ListenerAt + strlen('addEventListener("click", '), 32);
    check(
        $w71PublishAt !== false && str_starts_with($w71ListenerHead, 'async'),
        'w71 publish-publish click listener is async',
        $w71ListenerHead
    );

    if (DIRECTORY_SEPARATOR === '/') {
        // 引擎级：next_attempt_at=null 的隔离任务，task.retry 能在一次 reconcile 内拉起为 RUNNING。
        $w58Root = $tmp . '/w58root';
        foreach (['/config/tvlist', '/config/encoding-params/h264-360', '/var/state', '/var/log', '/var/media', '/var/run'] as $w58Dir) {
            @mkdir($w58Root . $w58Dir, 0700, true);
        }
        copy($root . '/config/plugins.php', $w58Root . '/config/plugins.php');
        foreach (glob($root . '/config/encoding-params/h264-360/*') ?: [] as $w58Src) {
            copy($w58Src, $w58Root . '/config/encoding-params/h264-360/' . basename($w58Src));
        }
        $w58Fake = $w58Root . '/fake-ffmpeg';
        file_put_contents($w58Fake, "#!/bin/sh\nsleep 30\n");
        chmod($w58Fake, 0755);
        file_put_contents(
            $w58Root . '/config/tvlist/w58.tvlist',
            "#type transcode\n#enabled true\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
            . "#outputs.0.path {$w58Root}/var/media/w58\n#outputs.0.segment 2\n#outputs.0.list 4\n"
        );
        $w58Db = $w58Root . '/var/state/transcoder.sqlite';
        $w58Live = StateStore::open($w58Db);
        $w58Backend = new ProcessBackend($w58Root . '/var/log', $w58Root . '/var/media');
        $w58Sup = new Supervisor($w58Live, $w58Backend);
        $w58Ctx = new \Streaming\Contract\RuntimeContext(
            root: $w58Root,
            paths: [
                'config' => $w58Root . '/config',
                'encoding_params' => $w58Root . '/config/encoding-params',
                'tvlist' => $w58Root . '/config/tvlist',
                'media' => $w58Root . '/var/media',
                'logs' => $w58Root . '/var/log',
            ],
            ffmpeg: $w58Fake,
            ffprobe: $w58Fake,
            capabilities: null,
        );
        $w58Engine = new \Streaming\Kernel\ReconcileEngine(
            $w58Live,
            new ConfigLoader(),
            $planner,
            new \Streaming\Kernel\PreflightRunner(),
            $w58Sup,
            $w58Ctx,
            $w58Root . '/config/tvlist',
            true
        );
        $w58Config = [
            'paths' => [
                'root' => $w58Root,
                'config' => $w58Root . '/config',
                'tvlist' => $w58Root . '/config/tvlist',
                'encoding_params' => $w58Root . '/config/encoding-params',
                'state' => $w58Db,
                'logs' => $w58Root . '/var/log',
                'media' => $w58Root . '/var/media',
                'socket' => '',
            ],
            'ffmpeg' => $w58Fake,
            'ffprobe' => $w58Fake,
            'control' => ['listen' => 'tcp://127.0.0.1:19997'],
            'runtime' => ['tick_ms' => 1000, 'lease_ttl' => 5, 'max_spawn_per_cycle' => 3],
        ];
        $w58Server = new \Streaming\Control\ControlServer(
            'tcp://127.0.0.1:19997',
            $w58Live,
            $w58Engine,
            $w58Sup,
            $w58Ctx,
            $w58Config,
            null,
            null
        );
        // 先建频道并把主任务做成“旧版隔离”：QUARANTINED + next_attempt_at=null。
        $w58Engine->reconcileOnce(3);
        $w58Sup->stopChannel('w58');
        $w58Live->updateTask('w58:main', ['state' => 'QUARANTINED', 'attempts' => 5, 'next_attempt_at' => null]);
        $w58Live->setObservedState('w58', 'QUARANTINED');
        $w58Retry = $w58Server->handle([
            'request_id' => 'w58-retry', 'actor' => 'test', 'action' => 'task.retry', 'payload' => ['channel' => 'w58'],
        ]);
        $w58TaskRow = $w58Live->getTask('w58:main');
        check(
            ($w58Retry['ok'] ?? false) === true && ($w58Retry['data']['retried'] ?? false) === true,
            'w58 retry accepted',
            (string)json_encode($w58Retry['code'] ?? '')
        );
        check(
            ($w58TaskRow['state'] ?? '') === 'RUNNING' && (int)($w58TaskRow['attempts'] ?? 0) === 1,
            'w58 retry starts task within one reconcile',
            (string)($w58TaskRow['state'] ?? '?')
        );
        check(
            in_array('task.retry', array_column($w58Live->listEvents('w58', 50), 'kind'), true),
            'w58 retry event recorded'
        );
        // restart 不清隔离：把任务再做成隔离态，restart 应保持 QUARANTINED 并给出提示。
        $w58Sup->stopChannel('w58');
        $w58Live->updateTask('w58:main', ['state' => 'QUARANTINED', 'attempts' => 5, 'next_attempt_at' => null]);
        $w58Restart = $w58Server->handle([
            'request_id' => 'w58-restart', 'actor' => 'test', 'action' => 'restart', 'payload' => ['channel' => 'w58'],
        ]);
        $w58TaskRow = $w58Live->getTask('w58:main');
        check(
            ($w58Restart['ok'] ?? false) === true && ($w58Restart['data']['quarantined'] ?? false) === true
                && (string)($w58TaskRow['state'] ?? '') === 'QUARANTINED',
            'w58 restart does not clear quarantine',
            (string)($w58TaskRow['state'] ?? '?')
        );
        check(
            str_contains((string)($w58Restart['data']['retry_hint'] ?? ''), 'task.retry'),
            'w58 restart points to retry'
        );
        $w58Sup->stopChannel('w58');
    }

    // W58：发布入口 —— 推导模式必须显式标注“未发布”，并提供一键发布按钮。
    $w58Derived = \Streaming\Http\View::services([
        'services' => [[
            'channel' => 'qa-live', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath',
            'path' => '/live/qa-live', 'url' => '/live/qa-live/playlist.m3u8', 'access' => 'intranet',
            'status' => 'unpublished', 'published' => false,
            'probe' => ['state' => 'invalid', 'reason' => '入口不可访问', 'http_status' => 404],
        ]],
        'source' => 'derived', 'total' => 1, 'active' => 0, 'ports' => 0, 'errors' => 0,
    ], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(
        str_contains($w58Derived, '尚未发布') && str_contains($w58Derived, '未发布'),
        'w58 services page marks derived entries unpublished'
    );
    check(
        str_contains($w58Derived, 'data-action="publish-publish"') && str_contains($w58Derived, 'data-channel="qa-live"'),
        'w58 services page offers one-click publish'
    );
    $w58Published = \Streaming\Http\View::services([
        'services' => [[
            'id' => 'svc-qa-live-hls-abc', 'channel' => 'qa-live', 'output' => 'hls', 'kind' => 'HLS',
            'mode' => 'frampp-subpath', 'path' => '/live/qa-live', 'url' => '/live/qa-live/playlist.m3u8',
            'access' => 'intranet', 'status' => 'active', 'published' => true,
            'probe' => ['state' => 'valid', 'reason' => '', 'http_status' => 200],
        ]],
        'source' => 'publish.json', 'total' => 1, 'active' => 1, 'ports' => 0, 'errors' => 0,
    ], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(
        !str_contains($w58Published, 'data-action="publish-publish"') && str_contains($w58Published, 'data-action="publish-edit"'),
        'w58 published entries show edit not publish'
    );
    check(str_contains($w58View, '重试发布') && str_contains($w58View, 'wiz-publish-policy'), 'w58 channel page hints auto publish/retry');
    $w58Install = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/build-package.sh');
    check(
        str_contains($w58Install, '/live/<频道ID>/') && str_contains($w58Install, '默认不会自动发布'),
        'w58 install doc documents publish step'
    );

    // W64：默认不安装 systemd 服务（用 bin/start.sh/stop.sh/status.sh 手动启停）；显式 --supervisor systemd 才装。
    $w64Install = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/install.sh');
    check(str_contains($w64Install, 'SUPERVISOR="none"'), 'w64 install defaults supervisor=none');
    check(!preg_match('/^SUPERVISOR="auto"/m', $w64Install), 'w64 install no longer defaults to auto');
    check(
        str_contains($w64Install, '[--supervisor none|systemd|systemd-user|auto]')
            && str_contains($w64Install, '默认 none'),
        'w64 install help documents default none'
    );
    check(
        str_contains($w64Install, 'if [ "$SUPERVISOR" = "none" ]; then')
            && str_contains($w64Install, '未安装系统服务（默认）')
            && str_contains($w64Install, 'install-service.sh --subsystem $SUBSYSTEM --prefix $PREFIX --supervisor systemd'),
        'w64 none skips system service and prints start/stop/status hint'
    );
    check(
        str_contains($w64Install, 'install-service.sh" --subsystem "$SUBSYSTEM" --prefix "$PREFIX" --run-as "$RUN_AS" --supervisor "$SUPERVISOR"'),
        'w64 explicit systemd still installs unit'
    );
    check(str_contains($w64Install, 'var/state/php-path'), 'w64 install records php path for start.sh');
    $w64Start = (string)@file_get_contents($root . '/bin/start.sh');
    check(str_contains($w64Start, 'php-path'), 'w64 start.sh reads recorded php path');
    check(
        str_contains($w64Start, 'var/run') && str_contains($w64Start, 'var/log') && str_contains($w64Start, 'var/state'),
        'w64 start.sh prepares state/log/run dirs'
    );
    check(!str_contains($w64Start, 'systemctl'), 'w64 start.sh does not depend on systemd');
    $w64Stop = (string)@file_get_contents($root . '/bin/stop.sh');
    $w64Status = (string)@file_get_contents($root . '/bin/status.sh');
    check(
        str_contains($w64Stop, 'kill -TERM') && str_contains($w64Status, 'transcoderd.pid'),
        'w64 stop/status use pid file'
    );
    $w64Upgrade = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/upgrade.sh');
    check(
        str_contains($w64Upgrade, 'has_systemd_unit') && str_contains($w64Upgrade, '"$PREFIX/bin/stop.sh"')
            && str_contains($w64Upgrade, '"$PREFIX/bin/start.sh"'),
        'w64 upgrade falls back to start/stop scripts without systemd'
    );
    check(
        str_contains($w58Install, 'bin/start.sh') && str_contains($w58Install, '默认不装系统服务')
            && str_contains($w58Install, '--supervisor systemd'),
        'w64 INSTALL template documents install -> start.sh and optional systemd'
    );

    if (DIRECTORY_SEPARATOR === '/') {
        // 真跑 prefix 内的 start/stop/status：php-path 记录、pid 文件、var/run 创建都要生效。
        $w64Prefix = $tmp . '/w64prefix';
        @mkdir($w64Prefix . '/bin', 0700, true);
        @mkdir($w64Prefix . '/var/state', 0700, true);
        foreach (['start.sh', 'stop.sh', 'status.sh'] as $w64Script) {
            copy($root . '/bin/' . $w64Script, $w64Prefix . '/bin/' . $w64Script);
            chmod($w64Prefix . '/bin/' . $w64Script, 0755);
        }
        file_put_contents(
            $w64Prefix . '/bin/transcoderd',
            "<?php\n// 测试桩：保持运行直到被停止\nfor (\$i = 0; \$i < 600; \$i++) { usleep(100000); }\n"
        );
        $w64Php = phpCliBinary();
        $w64Wrapper = $tmp . '/w64-php';
        if (preg_match('/^php(\d+(\.\d+)*)?(\.exe)?$/', strtolower(basename($w64Php))) === 1) {
            file_put_contents($w64Wrapper, "#!/bin/sh\nexec '" . $w64Php . "' \"\$@\"\n");
        } else {
            file_put_contents($w64Wrapper, "#!/bin/sh\nexec '" . $w64Php . "' php-cli \"\$@\"\n");
        }
        chmod($w64Wrapper, 0755);
        file_put_contents($w64Prefix . '/var/state/php-path', $w64Wrapper . "\n");
        @exec('env -u TVA_PHP -u FRAMPP_HOME bash ' . escapeshellarg($w64Prefix . '/bin/start.sh') . ' 2>&1', $w64Out, $w64Rc);
        check(
            $w64Rc === 0 && is_file($w64Prefix . '/var/state/transcoderd.pid') && is_dir($w64Prefix . '/var/run'),
            'w64 start.sh starts with recorded php and creates runtime dirs',
            trim(implode(' ', (array)$w64Out))
        );
        @exec('env -u TVA_PHP bash ' . escapeshellarg($w64Prefix . '/bin/status.sh') . ' 2>&1', $w64StOut, $w64StRc);
        check(
            $w64StRc === 0 && str_contains(implode(' ', (array)$w64StOut), 'running'),
            'w64 status.sh reports running',
            trim(implode(' ', (array)$w64StOut))
        );
        @exec('env -u TVA_PHP bash ' . escapeshellarg($w64Prefix . '/bin/stop.sh') . ' 2>&1', $w64StopOut, $w64StopRc);
        check(
            $w64StopRc === 0 && !is_file($w64Prefix . '/var/state/transcoderd.pid'),
            'w64 stop.sh stops cleanly',
            trim(implode(' ', (array)$w64StopOut))
        );
        @exec('bash ' . escapeshellarg($w64Prefix . '/bin/status.sh') . ' 2>&1', $w64StOut2, $w64StRc2);
        check($w64StRc2 !== 0, 'w64 status.sh reports stopped after stop');
    }

    // W113/R1：--run-as 非 root + --supervisor none 前缀经 root 升级/回滚/启动时按运行用户降权；
    // status/stop 区分 EPERM 与进程不存在（不误报 stopped、不删仍存活进程的 pid 文件）。
    $r1StartSrc = (string)@file_get_contents($root . '/bin/start.sh');
    check(
        str_contains($r1StartSrc, 'orig_args=("$@")')
            && str_contains($r1StartSrc, 'stat -c \'%U\' "$PREFIX/var/state"')
            && str_contains($r1StartSrc, 'stat -c \'%U\' "$PREFIX"')
            && str_contains($r1StartSrc, '[ "$run_user" != "root" ]')
            && str_contains($r1StartSrc, 'runuser -u "$run_user" -- "$self"')
            && str_contains($r1StartSrc, "su -s /bin/sh -c 'exec \"\$0\" \"\$@\"' \"\$run_user\" \"\$self\"")
            && str_contains($r1StartSrc, '${orig_args[@]+"${orig_args[@]}"}')
            && !str_contains($r1StartSrc, '建议以该用户运行'),
        'r1 start.sh auto-drops root to prefix run user with original args'
    );
    $r1StatusSrc = (string)@file_get_contents($root . '/bin/status.sh');
    check(
        str_contains($r1StatusSrc, 'proc_exists()')
            && str_contains($r1StatusSrc, '[ -d "/proc/$pid" ]')
            && str_contains($r1StatusSrc, 'proc_exists "$pid"')
            && str_contains($r1StatusSrc, 'running pid=$pid（由其他用户 $owner 运行；当前用户无权限检查和停止）')
            && strpos($r1StatusSrc, 'proc_exists "$pid"') !== false
            && strpos($r1StatusSrc, 'proc_exists "$pid"') < strpos($r1StatusSrc, 'rm -f "$PID_FILE"')
            && str_contains($r1StatusSrc, 'stopped（pid 文件已失效）'),
        'r1 status.sh treats EPERM process as running and cleans only dead pid'
    );
    $r1StopSrc = (string)@file_get_contents($root . '/bin/stop.sh');
    check(
        str_contains($r1StopSrc, 'proc_exists()')
            && str_contains($r1StopSrc, 'proc_exists "$pid"')
            && str_contains($r1StopSrc, '无权限停止（由其他用户 $owner 运行）')
            && str_contains($r1StopSrc, 'exit 4')
            && strpos($r1StopSrc, 'proc_exists "$pid"') !== false
            && strpos($r1StopSrc, 'proc_exists "$pid"') < strpos($r1StopSrc, 'rm -f "$PID_FILE"')
            && str_contains($r1StopSrc, 'kill -TERM') && str_contains($r1StopSrc, 'kill -KILL'),
        'r1 stop.sh refuses EPERM without deleting pid or claiming stopped'
    );
    $r1UpgradeSrc = (string)@file_get_contents(dirname(__DIR__, 2) . '/shared/install/upgrade.sh');
    check(
        str_contains($r1UpgradeSrc, 'svc_run_user()')
            && str_contains($r1UpgradeSrc, 'stat -c \'%U\' "$PREFIX/var/state"')
            && str_contains($r1UpgradeSrc, 'stat -c \'%U\' "$PREFIX"')
            && str_contains($r1UpgradeSrc, 'run_as_owner()')
            && str_contains($r1UpgradeSrc, 'runuser -u "$owner" -- "$@"')
            && str_contains($r1UpgradeSrc, "su -s /bin/sh -c 'exec \"\$0\" \"\$@\"' \"\$owner\" \"\$@\"")
            && str_contains($r1UpgradeSrc, 'run_as_owner "$owner" "$PREFIX/bin/stop.sh"')
            && str_contains($r1UpgradeSrc, 'run_as_owner "$owner" "$PREFIX/bin/start.sh"')
            && str_contains($r1UpgradeSrc, 'if [ -n "$STOP_CMD" ]; then bash -c "$STOP_CMD"')
            && str_contains($r1UpgradeSrc, 'if [ -n "$START_CMD" ]; then bash -c "$START_CMD"'),
        'r1 upgrade.sh drops privileges for start/stop scripts only'
    );

    $r1OwnerName = static function (string $path): string {
        $uid = @fileowner($path);
        if ($uid === false) {
            return '';
        }
        if (function_exists('posix_getpwuid')) {
            $pw = posix_getpwuid($uid);
            if (is_array($pw) && isset($pw['name'])) {
                return (string)$pw['name'];
            }
        }
        return (string)$uid;
    };
    $r1IsRoot = DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0;
    if ($r1IsRoot) {
        $r1HasRunuser = trim((string)@shell_exec('command -v runuser 2>/dev/null || true')) !== '';
        $r1User = '';
        foreach (['nobody', 'daemon'] as $r1Cand) {
            $r1CandOut = [];
            $r1CandRc = 1;
            @exec('id -u ' . escapeshellarg($r1Cand) . ' >/dev/null 2>&1', $r1CandOut, $r1CandRc);
            if ($r1CandRc === 0) {
                $r1User = $r1Cand;
                break;
            }
        }
        if ($r1HasRunuser && $r1User !== '') {
            $r1Base = rtrim(sys_get_temp_dir(), '/') . '/tva-r1-' . bin2hex(random_bytes(4));
            $r1Php = phpCliBinary();
            $r1PidA = '';
            $r1PidB = '';
            try {
                // 场景 A：前缀属主为非 root 用户，root 调 start.sh → 自动降权（含带空格路径与 --php 参数传递）。
                $r1PrefixA = $r1Base . ' space/prefix';
                @mkdir($r1PrefixA . '/bin', 0755, true);
                @mkdir($r1PrefixA . '/var/state', 0755, true);
                @mkdir($r1PrefixA . '/var/log', 0755, true);
                @mkdir($r1PrefixA . '/var/run', 0755, true);
                @chmod($r1Base, 0755);
                @chmod($r1Base . ' space', 0755);
                foreach (['start.sh', 'stop.sh', 'status.sh'] as $r1Script) {
                    copy($root . '/bin/' . $r1Script, $r1PrefixA . '/bin/' . $r1Script);
                    chmod($r1PrefixA . '/bin/' . $r1Script, 0755);
                }
                file_put_contents(
                    $r1PrefixA . '/bin/transcoderd',
                    "<?php\nfor (\$i = 0; \$i < 600; \$i++) { usleep(100000); }\n"
                );
                $r1WrapperA = $r1PrefixA . '/php-run';
                file_put_contents($r1WrapperA, "#!/bin/sh\nexec '" . $r1Php . "' \"\$@\"\n");
                chmod($r1WrapperA, 0755);
                @exec('chown -R ' . escapeshellarg($r1User) . ' ' . escapeshellarg($r1PrefixA) . ' 2>/dev/null');
                $r1AOut = [];
                $r1ARc = -1;
                @exec('env -u TVA_PHP -u FRAMPP_HOME bash ' . escapeshellarg($r1PrefixA . '/bin/start.sh')
                    . ' --php ' . escapeshellarg($r1WrapperA) . ' 2>&1', $r1AOut, $r1ARc);
                $r1APidFile = $r1PrefixA . '/var/state/transcoderd.pid';
                $r1PidA = is_file($r1APidFile) ? trim((string)file_get_contents($r1APidFile)) : '';
                $r1AProcOwner = ($r1PidA !== '' && is_dir('/proc/' . $r1PidA)) ? $r1OwnerName('/proc/' . $r1PidA) : '';
                $r1AFileOwner = is_file($r1APidFile) ? $r1OwnerName($r1APidFile) : '';
                check(
                    $r1ARc === 0 && $r1PidA !== '' && $r1AProcOwner === $r1User && $r1AFileOwner === $r1User,
                    'r1 start.sh as root auto-drops to prefix owner and preserves args',
                    'rc=' . $r1ARc . ' pid=' . $r1PidA . ' proc_owner=' . $r1AProcOwner
                        . ' pid_owner=' . $r1AFileOwner . ' out=' . implode(' ', (array)$r1AOut)
                );
                $r1AStOut = [];
                $r1AStRc = -1;
                @exec('runuser -u ' . escapeshellarg($r1User) . ' -- env -u TVA_PHP bash '
                    . escapeshellarg($r1PrefixA . '/bin/status.sh') . ' 2>&1', $r1AStOut, $r1AStRc);
                check(
                    $r1AStRc === 0 && str_contains(implode(' ', (array)$r1AStOut), 'running pid=' . $r1PidA),
                    'r1 dropped daemon reported running by run-user status.sh',
                    'rc=' . $r1AStRc . ' out=' . implode(' ', (array)$r1AStOut)
                );
                $r1AStopOut = [];
                $r1AStopRc = -1;
                @exec('runuser -u ' . escapeshellarg($r1User) . ' -- env -u TVA_PHP bash '
                    . escapeshellarg($r1PrefixA . '/bin/stop.sh') . ' 2>&1', $r1AStopOut, $r1AStopRc);
                for ($r1Wait = 0; $r1Wait < 30 && $r1PidA !== '' && is_dir('/proc/' . $r1PidA); $r1Wait++) {
                    usleep(100000);
                }
                check(
                    $r1AStopRc === 0 && !is_file($r1APidFile) && ($r1PidA === '' || !is_dir('/proc/' . $r1PidA)),
                    'r1 run-user stop.sh stops own daemon',
                    'rc=' . $r1AStopRc . ' out=' . implode(' ', (array)$r1AStopOut)
                );
                $r1PidA = '';

                // 场景 B：root 属主前缀 + root 进程 → 非 root status 视为运行中(0)，stop 拒绝且不删 pid、不停进程。
                $r1PrefixB = $r1Base . '/rootprefix';
                @mkdir($r1PrefixB . '/bin', 0755, true);
                @mkdir($r1PrefixB . '/var/state', 0755, true);
                @mkdir($r1PrefixB . '/var/log', 0755, true);
                @mkdir($r1PrefixB . '/var/run', 0755, true);
                @chmod($r1PrefixB, 0755);
                foreach (['start.sh', 'stop.sh', 'status.sh'] as $r1Script) {
                    copy($root . '/bin/' . $r1Script, $r1PrefixB . '/bin/' . $r1Script);
                    chmod($r1PrefixB . '/bin/' . $r1Script, 0755);
                }
                file_put_contents(
                    $r1PrefixB . '/bin/transcoderd',
                    "<?php\nfor (\$i = 0; \$i < 600; \$i++) { usleep(100000); }\n"
                );
                $r1WrapperB = $r1PrefixB . '/php-run';
                file_put_contents($r1WrapperB, "#!/bin/sh\nexec '" . $r1Php . "' \"\$@\"\n");
                chmod($r1WrapperB, 0755);
                $r1BOut = [];
                $r1BRc = -1;
                @exec('env -u TVA_PHP -u FRAMPP_HOME bash ' . escapeshellarg($r1PrefixB . '/bin/start.sh')
                    . ' --php ' . escapeshellarg($r1WrapperB) . ' 2>&1', $r1BOut, $r1BRc);
                $r1BPidFile = $r1PrefixB . '/var/state/transcoderd.pid';
                $r1PidB = is_file($r1BPidFile) ? trim((string)file_get_contents($r1BPidFile)) : '';
                $r1BProcOwner = ($r1PidB !== '' && is_dir('/proc/' . $r1PidB)) ? $r1OwnerName('/proc/' . $r1PidB) : '';
                $r1BStOut = [];
                $r1BStRc = -1;
                @exec('bash ' . escapeshellarg($r1PrefixB . '/bin/status.sh') . ' 2>&1', $r1BStOut, $r1BStRc);
                check(
                    $r1BRc === 0 && $r1PidB !== '' && $r1BProcOwner === 'root'
                        && $r1BStRc === 0 && str_contains(implode(' ', (array)$r1BStOut), 'running pid=' . $r1PidB),
                    'r1 root-owned prefix keeps root behavior unchanged',
                    'rc=' . $r1BRc . ' owner=' . $r1BProcOwner . ' status_rc=' . $r1BStRc
                        . ' out=' . implode(' ', (array)$r1BOut) . ' ' . implode(' ', (array)$r1BStOut)
                );
                $r1BOtherStOut = [];
                $r1BOtherStRc = -1;
                @exec('runuser -u ' . escapeshellarg($r1User) . ' -- env -u TVA_PHP bash '
                    . escapeshellarg($r1PrefixB . '/bin/status.sh') . ' 2>&1', $r1BOtherStOut, $r1BOtherStRc);
                $r1BOtherStText = implode(' ', (array)$r1BOtherStOut);
                check(
                    $r1BOtherStRc === 0 && str_contains($r1BOtherStText, 'running pid=' . $r1PidB)
                        && str_contains($r1BOtherStText, '由其他用户 root 运行')
                        && str_contains($r1BOtherStText, '当前用户无权限检查和停止')
                        && is_file($r1BPidFile),
                    'r1 non-root status.sh reports root process as running (EPERM)',
                    'rc=' . $r1BOtherStRc . ' out=' . $r1BOtherStText
                );
                $r1BOtherStopOut = [];
                $r1BOtherStopRc = -1;
                @exec('runuser -u ' . escapeshellarg($r1User) . ' -- env -u TVA_PHP bash '
                    . escapeshellarg($r1PrefixB . '/bin/stop.sh') . ' 2>&1', $r1BOtherStopOut, $r1BOtherStopRc);
                $r1BOtherStopText = implode(' ', (array)$r1BOtherStopOut);
                check(
                    $r1BOtherStopRc === 4 && str_contains($r1BOtherStopText, '无权限停止')
                        && str_contains($r1BOtherStopText, '由其他用户 root 运行')
                        && !str_contains($r1BOtherStopText, '未运行')
                        && is_file($r1BPidFile) && $r1PidB !== '' && is_dir('/proc/' . $r1PidB),
                    'r1 non-root stop.sh refuses root process without deleting pid',
                    'rc=' . $r1BOtherStopRc . ' out=' . $r1BOtherStopText
                );
                $r1BStopOut = [];
                $r1BStopRc = -1;
                @exec('bash ' . escapeshellarg($r1PrefixB . '/bin/stop.sh') . ' 2>&1', $r1BStopOut, $r1BStopRc);
                for ($r1Wait = 0; $r1Wait < 30 && $r1PidB !== '' && is_dir('/proc/' . $r1PidB); $r1Wait++) {
                    usleep(100000);
                }
                check(
                    $r1BStopRc === 0 && !is_file($r1BPidFile) && ($r1PidB === '' || !is_dir('/proc/' . $r1PidB)),
                    'r1 root stop.sh still stops root process and cleans pid',
                    'rc=' . $r1BStopRc . ' out=' . implode(' ', (array)$r1BStopOut)
                );
                $r1PidB = '';
            } finally {
                if ($r1PidA !== '' && is_dir('/proc/' . $r1PidA)) {
                    @exec('kill -KILL ' . (int)$r1PidA . ' 2>/dev/null');
                }
                if ($r1PidB !== '' && is_dir('/proc/' . $r1PidB)) {
                    @exec('kill -KILL ' . (int)$r1PidB . ' 2>/dev/null');
                }
                @exec('rm -rf ' . escapeshellarg($r1Base) . ' 2>/dev/null');
            }
        }
    }

    // W65：HLS 过期切片删除（delete_segments + outputs[].deleteThreshold）与默认输出目录跟随 paths.media。
    $w65Base = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#inputs.0.test.timecode false\n#outputs.0.name hls\n#outputs.0.type hls\n"
        . "#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w65-hls\n#outputs.0.segment 2\n#outputs.0.list 6\n";
    $w65Argv = $planner->plan($loader->loadString($w65Base, 'w65a'), $context)->processes[0]->argv;
    $w65FlagsAt = array_search('-hls_flags', $w65Argv, true);
    check(
        $w65FlagsAt !== false && (string)($w65Argv[$w65FlagsAt + 1] ?? '') === 'omit_endlist+delete_segments+temp_file+independent_segments',
        'w65 hls flags include delete_segments'
    );
    $w65ThAt = array_search('-hls_delete_threshold', $w65Argv, true);
    check(
        $w65ThAt !== false && (string)($w65Argv[$w65ThAt + 1] ?? '') === '3',
        'w65 hls delete threshold default is 3',
        $w65ThAt === false ? 'missing' : (string)($w65Argv[$w65ThAt + 1] ?? '')
    );
    $w65CustomArgv = $planner->plan(
        $loader->loadString($w65Base . "#outputs.0.deleteThreshold 7\n", 'w65b'),
        $context
    )->processes[0]->argv;
    $w65CustomAt = array_search('-hls_delete_threshold', $w65CustomArgv, true);
    check(
        $w65CustomAt !== false && (string)($w65CustomArgv[$w65CustomAt + 1] ?? '') === '7',
        'w65 hls delete threshold configurable'
    );
    $w65BadError = '';
    try {
        $planner->plan($loader->loadString($w65Base . "#outputs.0.deleteThreshold 200\n", 'w65bad'), $context);
    } catch (\Throwable $e) {
        $w65BadError = $e->getMessage();
    }
    check(str_contains($w65BadError, 'deleteThreshold'), 'w65 invalid deleteThreshold rejected', $w65BadError);
    $w65ZeroError = '';
    try {
        $planner->plan($loader->loadString($w65Base . "#outputs.0.deleteThreshold 0\n", 'w65zero'), $context);
    } catch (\Throwable $e) {
        $w65ZeroError = $e->getMessage();
    }
    check(str_contains($w65ZeroError, 'deleteThreshold'), 'w65 deleteThreshold 0 rejected (ffmpeg needs >=1)', $w65ZeroError);
    // ABR 分支同样带 delete_segments/threshold。
    $w65AbrRaw = $w65Base
        . "#outputs.0.abr.enabled true\n#outputs.0.abr.renditions.0.profile h264-720\n"
        . "#outputs.0.abr.renditions.1.profile h264-360\n";
    $w65AbrArgv = $planner->plan($loader->loadString($w65AbrRaw, 'w65abr'), $context)->processes[0]->argv;
    $w65AbrFlags = array_search('-hls_flags', $w65AbrArgv, true);
    $w65AbrTh = array_search('-hls_delete_threshold', $w65AbrArgv, true);
    check(
        $w65AbrFlags !== false && (string)($w65AbrArgv[$w65AbrFlags + 1] ?? '') === 'omit_endlist+delete_segments+temp_file+independent_segments'
            && $w65AbrTh !== false && (string)($w65AbrArgv[$w65AbrTh + 1] ?? '') === '3',
        'w65 abr hls flags include delete_segments'
    );
    // 默认输出目录跟随配置的媒体根目录（paths.media），不再写死 /data/streaming。
    $w65Config = require $root . '/config/app.php';
    check(
        ($w65Config['paths']['media'] ?? '') === $root . '/var/media',
        'w65 default media path is under prefix',
        (string)($w65Config['paths']['media'] ?? '')
    );
    $w65Media = $tmp . '/media-root';
    $w65NewHtml = \Streaming\Http\View::newChannel(['csrf' => 'c', 'user' => 'admin', 'online' => true, 'media' => $w65Media, 'advanced' => true]);
    check(
        str_contains($w65NewHtml, $w65Media . '/hls/new-channel')
            || str_contains($w65NewHtml, str_replace('\\', '\\\\', $w65Media) . '/hls/new-channel'),
        'w65 new channel default output follows paths.media'
    );
    check(!str_contains($w65NewHtml, '/data/streaming'), 'w65 new channel default has no /data/streaming');
    check(
        str_contains(
            $w65NewHtml,
            '"media":' . (string)json_encode($w65Media, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
        ),
        'w65 wizard init carries media root'
    );
    $w65NoMediaHtml = \Streaming\Http\View::newChannel(['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(!str_contains($w65NoMediaHtml, '/data/streaming'), 'w65 new channel without media has no /data/streaming');
    $w65HttpSrc = (string)@file_get_contents($root . '/src/Http/HttpKernel.php');
    $w65ViewSrc = (string)@file_get_contents($root . '/src/Http/View.php');
    check(
        !str_contains($w65HttpSrc, '/data/streaming') && !str_contains($w65ViewSrc, '/data/streaming'),
        'w65 no hardcoded /data/streaming in kernel/view'
    );
    check(
        str_contains($w65HttpSrc, "paths']['media']") && str_contains($w65ViewSrc, "media"),
        'w65 default output derives from configured media path'
    );
    // 用户自定义输出目录仍然生效（不被默认值覆盖）。
    $w65CustomPath = $tmp . '/w65-custom-out';
    $w65CustomPathArgv = $planner->plan(
        $loader->loadString(
            preg_replace('~^#outputs\.0\.path .*$~m', '#outputs.0.path ' . $w65CustomPath, $w65Base) ?: $w65Base,
            'w65c'
        ),
        $context
    )->processes[0]->argv;
    check(
        in_array($w65CustomPath . '/playlist.m3u8', $w65CustomPathArgv, true)
            && in_array($w65CustomPath . '/%06d.ts', $w65CustomPathArgv, true),
        'w65 custom output path still honored'
    );
    if (DIRECTORY_SEPARATOR === '/' && is_executable('/usr/bin/ffmpeg')) {
        // 真跑：list_size=3、deleteThreshold=2 → 磁盘上应稳定在 5 个切片附近，playlist 只引用现存切片。
        $w65Dir = $tmp . '/w65-real';
        @mkdir($w65Dir, 0700, true);
        $w65Cmd = '/usr/bin/ffmpeg -hide_banner -loglevel error -y -re -f lavfi -i testsrc2=size=320x180:rate=25 '
            . '-c:v libx264 -preset ultrafast -g 25 -pix_fmt yuv420p '
            . '-f hls -hls_time 1 -hls_list_size 3 -hls_flags append_list+omit_endlist+delete_segments+temp_file+independent_segments '
            . '-hls_delete_threshold 2 -hls_start_number_source epoch '
            . '-hls_segment_filename ' . escapeshellarg($w65Dir . '/%06d.ts') . ' '
            . escapeshellarg($w65Dir . '/playlist.m3u8');
        @exec('bash -c ' . escapeshellarg($w65Cmd . ' >/dev/null 2>&1 & pid=$!; sleep 9; kill -TERM $pid 2>/dev/null; wait $pid 2>/dev/null'));
        $w65Files = glob($w65Dir . '/*.ts') ?: [];
        $w65Count = count($w65Files);
        check($w65Count >= 3 && $w65Count <= 6, 'w65 real hls deletes expired segments', 'count=' . $w65Count);
        $w65Playlist = (string)@file_get_contents($w65Dir . '/playlist.m3u8');
        preg_match_all('/[0-9]+\.ts/', $w65Playlist, $w65Refs);
        $w65Missing = [];
        foreach ($w65Refs[0] ?? [] as $w65Seg) {
            if (!is_file($w65Dir . '/' . $w65Seg)) {
                $w65Missing[] = $w65Seg;
            }
        }
        check(count($w65Refs[0] ?? []) >= 1 && $w65Missing === [], 'w65 playlist segments exist after cleanup', implode(',', $w65Missing));
        $w65Probe = trim((string)@shell_exec(
            '/usr/bin/ffprobe -v error -select_streams v:0 -show_entries stream=codec_name,width,height -of csv=p=0 '
            . escapeshellarg($w65Dir . '/playlist.m3u8') . ' 2>/dev/null'
        ));
        check(str_starts_with($w65Probe, 'h264'), 'w65 playlist ffprobe parses after cleanup', $w65Probe);
    }

    // W66：过期切片兜底清理（CleanupManager::sweepSegments，daemon 周期任务 cleanup.segments）。
    $w66Store = StateStore::open($tmp . '/w66.sqlite');
    $w66Cleanup = new \Streaming\Infrastructure\CleanupManager($w66Store);
    $w66Dir = $tmp . '/w66-hls';
    @mkdir($w66Dir . '/preview', 0700, true);
    $w66Playlist = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:2\n";
    foreach (['ref1', 'ref2', 'ref3'] as $w66Ref) {
        $w66Playlist .= "#EXTINF:2,\n{$w66Ref}.ts\n";
        file_put_contents($w66Dir . "/{$w66Ref}.ts", str_repeat('r', 100));
        @touch($w66Dir . "/{$w66Ref}.ts", time() - 3600); // 被引用：再老也不删
    }
    file_put_contents($w66Dir . '/playlist.m3u8', $w66Playlist);
    foreach (['old1', 'old2', 'old3', 'old4', 'old5'] as $w66Old) {
        file_put_contents($w66Dir . "/{$w66Old}.ts", str_repeat('o', 100));
        @touch($w66Dir . "/{$w66Old}.ts", time() - 3600); // 更老的未引用：删
    }
    file_put_contents($w66Dir . '/fresh.ts', str_repeat('f', 100)); // 刚写入的未引用：保留
    file_put_contents($w66Dir . '/init.mp4', 'init');
    @touch($w66Dir . '/init.mp4', time() - 3600); // init 段不能删
    file_put_contents($w66Dir . '/preview/old.jpg', 'jpg');
    @touch($w66Dir . '/preview/old.jpg', time() - 3600); // preview 不能动
    file_put_contents($w66Dir . '/notes.txt', 'keep');
    @touch($w66Dir . '/notes.txt', time() - 3600); // 非切片不动
    $w66FileDir = $tmp . '/w66-file';
    @mkdir($w66FileDir, 0700, true);
    file_put_contents($w66FileDir . '/out.mp4', 'file-out');
    @touch($w66FileDir . '/out.mp4', time() - 3600); // file 输出不归兜底清理管

    $w66Store->upsertTask('w66:main', 'w66', 'main', 'on', 'h');
    $w66Store->updateTask('w66:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $w66Dir,
        'segment_duration' => 2, 'list_size' => 6, 'delete_threshold' => 3,
    ]);
    $w66Store->upsertTask('w66f:main', 'w66f', 'main', 'on', 'h');
    $w66Store->updateTask('w66f:main', [
        'state' => 'RUNNING', 'output_kind' => 'file', 'output_target' => $w66FileDir,
    ]);
    $w66Swept = $w66Cleanup->sweepSegments();
    $w66OldLeft = [];
    foreach (['old1', 'old2', 'old3', 'old4', 'old5'] as $w66Old) {
        if (is_file($w66Dir . "/{$w66Old}.ts")) {
            $w66OldLeft[] = $w66Old;
        }
    }
    check(
        $w66Swept['deleted'] === 5 && $w66OldLeft === [],
        'w66 sweep deletes five old unreferenced segments',
        'deleted=' . $w66Swept['deleted'] . ' left=' . implode(',', $w66OldLeft)
    );
    check(
        is_file($w66Dir . '/ref1.ts') && is_file($w66Dir . '/ref2.ts') && is_file($w66Dir . '/ref3.ts')
            && is_file($w66Dir . '/fresh.ts') && is_file($w66Dir . '/playlist.m3u8'),
        'w66 sweep keeps playlist-referenced and fresh segments'
    );
    check(
        is_file($w66Dir . '/init.mp4') && is_file($w66Dir . '/preview/old.jpg') && is_file($w66Dir . '/notes.txt'),
        'w66 sweep keeps init.mp4, preview and non-segment files'
    );
    check(is_file($w66FileDir . '/out.mp4'), 'w66 sweep does not touch file outputs');
    check(
        in_array('w66', $w66Swept['channels'], true) && $w66Swept['bytes'] >= 500,
        'w66 sweep reports channel and bytes',
        'bytes=' . $w66Swept['bytes']
    );
    $w66Events = array_values(array_filter(
        $w66Store->listEvents('w66', 50),
        static fn (array $e): bool => (string)($e['kind'] ?? '') === 'storage.sweep'
    ));
    check(
        count($w66Events) === 1
            && str_contains((string)($w66Events[0]['detail'] ?? ''), 'deleted=5')
            && str_contains((string)($w66Events[0]['detail'] ?? ''), 'window=60s'),
        'w66 storage.sweep event recorded',
        (string)($w66Events[0]['detail'] ?? '')
    );
    $w66Again = $w66Cleanup->sweepSegments();
    check($w66Again['deleted'] === 0, 'w66 sweep is idempotent');

    // 频道停止/无 playlist 遗留：按年龄删，保留窗口内最新分片。
    $w66StoppedDir = $tmp . '/w66-stopped';
    @mkdir($w66StoppedDir, 0700, true);
    foreach (['s-old1', 's-old2'] as $w66Name) {
        file_put_contents($w66StoppedDir . "/{$w66Name}.ts", 'old');
        @touch($w66StoppedDir . "/{$w66Name}.ts", time() - 3600);
    }
    file_put_contents($w66StoppedDir . '/s-fresh.ts', 'new');
    $w66Store->upsertTask('w66s:main', 'w66s', 'main', 'on', 'h');
    $w66Store->updateTask('w66s:main', [
        'state' => 'STOPPED', 'output_kind' => 'hls', 'output_target' => $w66StoppedDir,
        'segment_duration' => 2, 'list_size' => 6, 'delete_threshold' => 3,
    ]);
    $w66StoppedSwept = $w66Cleanup->sweepSegments();
    check(
        $w66StoppedSwept['deleted'] === 2 && !is_file($w66StoppedDir . '/s-old1.ts')
            && is_file($w66StoppedDir . '/s-fresh.ts'),
        'w66 stopped channel without playlist cleans by age and keeps fresh',
        'deleted=' . $w66StoppedSwept['deleted']
    );

    // 停止很久的频道：清单本身也过期 → 清单删除、其引用的旧分片一并按年龄清掉，新分片保留。
    $w66OldListDir = $tmp . '/w66-oldplaylist';
    @mkdir($w66OldListDir, 0700, true);
    file_put_contents($w66OldListDir . '/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\na.ts\n#EXTINF:2,\nb.ts\n");
    @touch($w66OldListDir . '/playlist.m3u8', time() - 3600);
    foreach (['a', 'b'] as $w66Name) {
        file_put_contents($w66OldListDir . "/{$w66Name}.ts", 'x');
        @touch($w66OldListDir . "/{$w66Name}.ts", time() - 3600);
    }
    file_put_contents($w66OldListDir . '/new.ts', 'y'); // 窗口内，保留
    $w66Store->upsertTask('w66o:main', 'w66o', 'main', 'on', 'h');
    $w66Store->updateTask('w66o:main', [
        'state' => 'STOPPED', 'output_kind' => 'hls', 'output_target' => $w66OldListDir,
        'segment_duration' => 2, 'list_size' => 6, 'delete_threshold' => 3,
    ]);
    $w66OldListSwept = $w66Cleanup->sweepSegments();
    check(
        $w66OldListSwept['deleted'] === 3
            && !is_file($w66OldListDir . '/playlist.m3u8')
            && !is_file($w66OldListDir . '/a.ts') && !is_file($w66OldListDir . '/b.ts')
            && is_file($w66OldListDir . '/new.ts'),
        'w66 stopped channel stale playlist and its old segments removed',
        'deleted=' . $w66OldListSwept['deleted']
    );
    // 运行中的频道即使清单较旧也不删清单（避免误删 ffmpeg 正在写的清单）。
    file_put_contents($w66OldListDir . '/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nnew.ts\n");
    @touch($w66OldListDir . '/playlist.m3u8', time() - 3600);
    $w66Store->updateTask('w66o:main', ['state' => 'RUNNING']);
    $w66RunningSwept = $w66Cleanup->sweepSegments();
    check(
        is_file($w66OldListDir . '/playlist.m3u8') && is_file($w66OldListDir . '/new.ts') && $w66RunningSwept['deleted'] === 0,
        'w66 running channel keeps its playlist even if mtime is old',
        'deleted=' . $w66RunningSwept['deleted']
    );

    // 窗口公式：window = max(60, (list + threshold) × segment) → 10s×6 + 10s×3 = 90s。
    $w66WinDir = $tmp . '/w66-window';
    @mkdir($w66WinDir, 0700, true);
    file_put_contents($w66WinDir . '/very-old.ts', 'x');
    @touch($w66WinDir . '/very-old.ts', time() - 120);
    file_put_contents($w66WinDir . '/within-window.ts', 'x');
    @touch($w66WinDir . '/within-window.ts', time() - 70);
    $w66Store->upsertTask('w66w:main', 'w66w', 'main', 'on', 'h');
    $w66Store->updateTask('w66w:main', [
        'state' => 'STOPPED', 'output_kind' => 'hls', 'output_target' => $w66WinDir,
        'segment_duration' => 10, 'list_size' => 6, 'delete_threshold' => 3,
    ]);
    $w66WinSwept = $w66Cleanup->sweepSegments();
    check(
        $w66WinSwept['deleted'] === 1 && !is_file($w66WinDir . '/very-old.ts')
            && is_file($w66WinDir . '/within-window.ts'),
        'w66 retention window follows list+threshold × segment',
        'deleted=' . $w66WinSwept['deleted']
    );

    // 配置与周期任务：默认 300s，0/off 关闭；HLS 任务带 list/threshold 标签。
    check(
        \Streaming\Infrastructure\CleanupManager::sweepIntervalSeconds(['runtime' => []]) === 300
            && \Streaming\Infrastructure\CleanupManager::sweepIntervalSeconds(['runtime' => ['segment_sweep_seconds' => 0]]) === 0
            && \Streaming\Infrastructure\CleanupManager::sweepIntervalSeconds(['runtime' => ['segment_sweep_seconds' => 'off']]) === 0
            && \Streaming\Infrastructure\CleanupManager::sweepIntervalSeconds(['runtime' => ['segment_sweep_seconds' => 45]]) === 45,
        'w66 sweep interval config default 300 and 0/off disables'
    );
    $w66Cfg = require $root . '/config/app.php';
    check(
        (int)($w66Cfg['runtime']['segment_sweep_seconds'] ?? 0) === 300,
        'w66 config defaults segment_sweep_seconds=300'
    );
    $w66CfgDir = $tmp . '/w66cfg';
    @mkdir($w66CfgDir, 0700, true);
    file_put_contents($w66CfgDir . '/runtime.json', (string)json_encode(['runtime' => ['segment_sweep_seconds' => 'off']]));
    $w66Merged = \Streaming\Kernel\App::mergeRuntimeOverrides(['runtime' => []], $w66CfgDir);
    check((int)($w66Merged['runtime']['segment_sweep_seconds'] ?? -1) === 0, 'w66 runtime.json off disables sweep');
    $w66Daemon = (string)@file_get_contents($root . '/bin/transcoderd');
    check(
        str_contains($w66Daemon, "'cleanup.segments'") && str_contains($w66Daemon, 'sweepIntervalSeconds')
            && str_contains($w66Daemon, 'if ($sweepSeconds > 0)') && str_contains($w66Daemon, 'sweepSegments()'),
        'w66 daemon registers cleanup.segments job conditionally'
    );
    $w66App = (string)@file_get_contents($root . '/src/Kernel/App.php');
    $w66Ctrl = (string)@file_get_contents($root . '/src/Control/ControlServer.php');
    check(
        str_contains($w66App, "'segment_sweep_seconds'") && str_contains($w66Ctrl, "'segment_sweep_seconds' => [0, 86400]"),
        'w66 runtime setting whitelisted and range-validated'
    );
    $w66SysHtml = \Streaming\Http\View::system([
        'state' => ['channels' => 0, 'tasks' => 0, 'integrity' => 'ok', 'lease' => null],
        'capabilities' => ['available' => false],
        'listen' => 'tcp://127.0.0.1:18199',
        'paths' => ['root' => '/x'],
        'runtime' => ['tick_ms' => 1000, 'segment_sweep_seconds' => 300, 'log_ffmpeg_level' => 'warning'],
    ], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(str_contains($w66SysHtml, 'data-runtime="segment_sweep_seconds"'), 'w66 system page exposes sweep interval');
    $w66Plan = $planner->plan($loader->loadString($w65Base, 'w66labels'), $context);
    check(
        ($w66Plan->processes[0]->labels['hlsListSize'] ?? '') === '6'
            && ($w66Plan->processes[0]->labels['hlsDeleteThreshold'] ?? '') === '3',
        'w66 hls plan carries list/threshold labels for sweep window'
    );

    // W67：预览/缩略图/雪碧图定期清理（CleanupManager::sweepPreviews，与 W66 同一周期任务）。
    $w67Base = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
        . "#outputs.0.path {$tmp}/w67-hls\n#preview.enabled true\n";
    $w67Plan = $planner->plan($loader->loadString($w67Base, 'w67a'), $context);
    $w67Preview = null;
    foreach ($w67Plan->processes as $w67P) {
        if ($w67P->role === 'preview') {
            $w67Preview = $w67P;
        }
    }
    check(
        ($w67Preview?->labels['previewRetention'] ?? '') === '21600'
            && ($w67Plan->processes[0]->labels['previewRetention'] ?? '') === '21600',
        'w67 preview retention default 6h on preview and main labels'
    );
    check(
        $w67Plan->todos() === [] || !in_array('todo.preview_retention', array_column($w67Plan->todos(), 'code'), true),
        'w67 preview retention todo removed from plan'
    );
    $w67Plugin = (string)@file_get_contents($root . '/src/Plugin/Transcode/Plugin.php');
    check(!str_contains($w67Plugin, 'todo.preview_retention'), 'w67 todo.preview_retention removed from source');
    $w67OffPlan = $planner->plan($loader->loadString($w67Base . "#preview.retention off\n", 'w67b'), $context);
    $w67OffLocal = null;
    foreach ($w67OffPlan->processes as $w67P) {
        if ($w67P->role === 'preview') {
            $w67OffLocal = $w67P;
        }
    }
    check(
        ($w67OffLocal?->labels['previewRetention'] ?? '') === '0'
            && ($w67OffPlan->processes[0]->labels['previewRetention'] ?? '') === '0',
        'w67 preview.retention off disables cleanup (label 0)'
    );
    $w67ShortPlan = $planner->plan($loader->loadString($w67Base . "#preview.retention 30s\n", 'w67c'), $context);
    $w67ShortLocal = null;
    foreach ($w67ShortPlan->processes as $w67P) {
        if ($w67P->role === 'preview') {
            $w67ShortLocal = $w67P;
        }
    }
    check(($w67ShortLocal?->labels['previewRetention'] ?? '') === '30', 'w67 preview retention 30s parsed');

    $w67Store = StateStore::open($tmp . '/w67.sqlite');
    $w67Cleanup = new \Streaming\Infrastructure\CleanupManager($w67Store);
    $w67Dir = $tmp . '/w67-preview';
    @mkdir($w67Dir . '/sub', 0700, true);
    $w67OldNames = ['20260101000001.jpg', '20260101000002.jpg', '20260101000003.jpg', '20260101000004.jpg', '20260101000005.jpg'];
    foreach ($w67OldNames as $w67Name) {
        file_put_contents($w67Dir . '/' . $w67Name, str_repeat('o', 100));
        @touch($w67Dir . '/' . $w67Name, time() - 7200);
    }
    file_put_contents($w67Dir . '/20260101010001.jpg', str_repeat('n', 100));
    file_put_contents($w67Dir . '/20260101010002.png', str_repeat('n', 100));
    file_put_contents($w67Dir . '/sprite.jpg', 'sprite-img');
    @touch($w67Dir . '/sprite.jpg', time() - 7200);
    file_put_contents($w67Dir . '/sprite.json', 'sprite-json');
    @touch($w67Dir . '/sprite.json', time() - 7200);
    file_put_contents($w67Dir . '/notes.txt', 'keep');
    @touch($w67Dir . '/notes.txt', time() - 7200);
    file_put_contents($w67Dir . '/sub/old.jpg', 'sub');
    @touch($w67Dir . '/sub/old.jpg', time() - 7200);
    $w67Store->upsertTask('w67:preview', 'w67', 'preview', 'on', 'h');
    $w67Store->updateTask('w67:preview', [
        'state' => 'RUNNING', 'output_kind' => 'preview', 'output_target' => $w67Dir, 'preview_retention' => 3600,
    ]);
    $w67Swept = $w67Cleanup->sweepPreviews();
    $w67Left = [];
    foreach ($w67OldNames as $w67Name) {
        if (is_file($w67Dir . '/' . $w67Name)) {
            $w67Left[] = $w67Name;
        }
    }
    check(
        $w67Swept['deleted'] === 5 && $w67Left === [],
        'w67 preview sweep deletes expired images only',
        'deleted=' . $w67Swept['deleted'] . ' left=' . implode(',', $w67Left)
    );
    check(
        is_file($w67Dir . '/20260101010001.jpg') && is_file($w67Dir . '/20260101010002.png'),
        'w67 preview sweep keeps fresh images'
    );
    check(
        is_file($w67Dir . '/sprite.jpg') && is_file($w67Dir . '/sprite.json'),
        'w67 preview sweep keeps current sprite pair even when old'
    );
    check(
        is_file($w67Dir . '/notes.txt') && is_file($w67Dir . '/sub/old.jpg'),
        'w67 preview sweep keeps non-images and subdirs'
    );
    $w67Events = array_values(array_filter(
        $w67Store->listEvents('w67', 50),
        static fn (array $e): bool => (string)($e['kind'] ?? '') === 'storage.preview_sweep'
    ));
    check(
        count($w67Events) === 1
            && str_contains((string)($w67Events[0]['detail'] ?? ''), 'deleted=5')
            && str_contains((string)($w67Events[0]['detail'] ?? ''), 'retention=3600s'),
        'w67 storage.preview_sweep event recorded',
        (string)($w67Events[0]['detail'] ?? '')
    );
    check($w67Cleanup->sweepPreviews()['deleted'] === 0, 'w67 preview sweep is idempotent');

    // 同一扩展名有多份 sprite（旧命名兼容）：只删较旧份，永远保留最新一份。
    file_put_contents($w67Dir . '/sprite.jpg', 'newest-sprite');
    @touch($w67Dir . '/sprite.jpg', time() - 10);
    file_put_contents($w67Dir . '/sprite_old.jpg', 'old-sprite');
    @touch($w67Dir . '/sprite_old.jpg', time() - 7200);
    $w67SpriteSwept = $w67Cleanup->sweepPreviews();
    check(
        $w67SpriteSwept['deleted'] === 1 && is_file($w67Dir . '/sprite.jpg') && !is_file($w67Dir . '/sprite_old.jpg'),
        'w67 sprite keeps newest file and removes older duplicates',
        'deleted=' . $w67SpriteSwept['deleted']
    );

    // preview.retention=off/0：不清。
    $w67OffDir = $tmp . '/w67-off';
    @mkdir($w67OffDir, 0700, true);
    file_put_contents($w67OffDir . '/old.jpg', 'x');
    @touch($w67OffDir . '/old.jpg', time() - 7200);
    $w67Store->upsertTask('w67off:preview', 'w67off', 'preview', 'on', 'h');
    $w67Store->updateTask('w67off:preview', [
        'state' => 'RUNNING', 'output_kind' => 'preview', 'output_target' => $w67OffDir, 'preview_retention' => 0,
    ]);
    $w67OffSwept = $w67Cleanup->sweepPreviews();
    check(
        $w67OffSwept['deleted'] === 0 && is_file($w67OffDir . '/old.jpg'),
        'w67 preview retention off leaves files untouched'
    );

    // 频道停止后遗留的预览图也能清；只有 hls 主任务（无 preview 任务）时也能按主任务的 retention 清。
    $w67StoppedDir = $tmp . '/w67-stopped';
    @mkdir($w67StoppedDir, 0700, true);
    file_put_contents($w67StoppedDir . '/old.jpg', 'x');
    @touch($w67StoppedDir . '/old.jpg', time() - 7200);
    $w67Store->upsertTask('w67s:preview', 'w67s', 'preview', 'on', 'h');
    $w67Store->updateTask('w67s:preview', [
        'state' => 'STOPPED', 'output_kind' => 'preview', 'output_target' => $w67StoppedDir, 'preview_retention' => 3600,
    ]);
    $w67HlsDir = $tmp . '/w67-hls';
    @mkdir($w67HlsDir . '/preview', 0700, true);
    file_put_contents($w67HlsDir . '/preview/old.jpg', 'x');
    @touch($w67HlsDir . '/preview/old.jpg', time() - 7200);
    $w67Store->upsertTask('w67h:main', 'w67h', 'main', 'on', 'h');
    $w67Store->updateTask('w67h:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $w67HlsDir, 'preview_retention' => 30,
    ]);
    $w67Mixed = $w67Cleanup->sweepPreviews();
    check(
        $w67Mixed['deleted'] === 2 && !is_file($w67StoppedDir . '/old.jpg') && !is_file($w67HlsDir . '/preview/old.jpg'),
        'w67 sweep handles stopped channel and hls-only preview dir',
        'deleted=' . $w67Mixed['deleted']
    );

    // 周期任务里一起调用 preview sweep；旧 cleanup.preview 任务移除。
    $w67Daemon = (string)@file_get_contents($root . '/bin/transcoderd');
    check(
        str_contains($w67Daemon, 'sweepPreviews()') && !str_contains($w67Daemon, "'cleanup.preview'")
            && str_contains($w67Daemon, 'cleanup.segments'),
        'w67 daemon runs preview sweep in the shared cleanup job'
    );
    $w67Scheduler = (string)@file_get_contents($root . '/src/Kernel/Scheduler.php');
    check(str_contains($w67Scheduler, 'catch (\\Throwable $e)'), 'w67 scheduler isolates cleanup failures');

    // W68：HLS 启动快速出播（hls.initTime 默认 1s + -hls_init_time + -force_key_frames 首段对齐）。
    $w68Base = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#inputs.0.test.timecode false\n#outputs.0.name hls\n#outputs.0.type hls\n"
        . "#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w68-hls\n#outputs.0.segment 6\n#outputs.0.list 3\n";
    $w68Argv = $planner->plan($loader->loadString($w68Base, 'w68a'), $context)->processes[0]->argv;
    $w68InitAt = array_search('-hls_init_time', $w68Argv, true);
    $w68FlagsAt = array_search('-hls_flags', $w68Argv, true);
    $w68FkAt = array_search('-force_key_frames', $w68Argv, true);
    $w68TimeAt = array_search('-hls_time', $w68Argv, true);
    check(
        $w68InitAt !== false && (string)($w68Argv[$w68InitAt + 1] ?? '') === '1'
            && $w68TimeAt !== false && (string)($w68Argv[$w68TimeAt + 1] ?? '') === '6'
            && $w68InitAt === $w68TimeAt + 2
            && $w68FlagsAt !== false && (string)($w68Argv[$w68FlagsAt + 1] ?? '') === 'omit_endlist+delete_segments+temp_file+independent_segments',
        'w68 default initTime 1s argv',
        implode(' ', array_slice($w68Argv, -14))
    );
    check(
        $w68FkAt !== false
            && (string)($w68Argv[$w68FkAt + 1] ?? '') === 'expr:if(lt(n_forced,3),gte(t,n_forced*1),gte(t,3+(n_forced-3)*6))',
        'w68 force_key_frames aligns first list segments',
        $w68FkAt === false ? 'missing' : (string)($w68Argv[$w68FkAt + 1] ?? '')
    );
    $w68Custom = $planner->plan(
        $loader->loadString($w68Base . "#outputs.0.segment 4\n#outputs.0.list 5\n#hls.initTime 0.5s\n", 'w68b'),
        $context
    )->processes[0]->argv;
    $w68CInit = array_search('-hls_init_time', $w68Custom, true);
    $w68CFk = array_search('-force_key_frames', $w68Custom, true);
    check(
        $w68CInit !== false && (string)($w68Custom[$w68CInit + 1] ?? '') === '0.5'
            && $w68CFk !== false
            && (string)($w68Custom[$w68CFk + 1] ?? '') === 'expr:if(lt(n_forced,5),gte(t,n_forced*0.5),gte(t,2.5+(n_forced-5)*4))',
        'w68 custom initTime and list expression',
        $w68CFk === false ? 'missing' : (string)($w68Custom[$w68CFk + 1] ?? '')
    );
    foreach (['off', '0'] as $w68OffValue) {
        $w68OffArgv = $planner->plan(
            $loader->loadString($w68Base . "#hls.initTime {$w68OffValue}\n", 'w68off' . $w68OffValue),
            $context
        )->processes[0]->argv;
        $w68OffFlags = array_search('-hls_flags', $w68OffArgv, true);
        check(
            !in_array('-hls_init_time', $w68OffArgv, true)
                && !in_array('-force_key_frames', $w68OffArgv, true)
                && $w68OffFlags !== false
                && (string)($w68OffArgv[$w68OffFlags + 1] ?? '') === 'append_list+omit_endlist+delete_segments+temp_file+independent_segments',
            'w68 initTime ' . $w68OffValue . ' disables fast start',
            implode(' ', array_slice($w68OffArgv, -12))
        );
    }
    $w68GeArgv = $planner->plan(
        $loader->loadString($w68Base . "#hls.initTime 6s\n", 'w68ge'),
        $context
    )->processes[0]->argv;
    check(
        !in_array('-hls_init_time', $w68GeArgv, true)
            && in_array('append_list+omit_endlist+delete_segments+temp_file+independent_segments', $w68GeArgv, true),
        'w68 initTime >= segment has no effect'
    );
    foreach (['abc', '999s', '-1s'] as $w68BadValue) {
        $w68BadError = '';
        try {
            $planner->plan($loader->loadString($w68Base . "#hls.initTime {$w68BadValue}\n", 'w68bad'), $context);
        } catch (\Throwable $e) {
            $w68BadError = $e->getMessage();
        }
        check(str_contains($w68BadError, 'hls.initTime'), 'w68 invalid initTime rejected: ' . $w68BadValue, $w68BadError);
    }
    // fMP4 分支同样带首段短切片，且 fmp4 参数不丢。
    $w68Fmp4Argv = $planner->plan(
        $loader->loadString($w68Base . "#hls.segmentType fmp4\n", 'w68fmp4'),
        $context
    )->processes[0]->argv;
    check(
        in_array('-hls_init_time', $w68Fmp4Argv, true) && in_array('-force_key_frames', $w68Fmp4Argv, true)
            && in_array('fmp4', $w68Fmp4Argv, true) && in_array('init.mp4', $w68Fmp4Argv, true),
        'w68 fmp4 keeps init segment and fast start'
    );
    // ABR 分支同样带首段短切片 + 每档强制关键帧（带流限定符）。
    $w68AbrArgv = $planner->plan(
        $loader->loadString(
            $w68Base . "#outputs.0.abr.enabled true\n#outputs.0.abr.renditions.0.profile h264-720\n"
                . "#outputs.0.abr.renditions.1.profile h264-360\n",
            'w68abr'
        ),
        $context
    )->processes[0]->argv;
    $w68AbrInit = array_search('-hls_init_time', $w68AbrArgv, true);
    $w68AbrFlags = array_search('-hls_flags', $w68AbrArgv, true);
    check(
        $w68AbrInit !== false && (string)($w68AbrArgv[$w68AbrInit + 1] ?? '') === '1'
            && $w68AbrFlags !== false && (string)($w68AbrArgv[$w68AbrFlags + 1] ?? '') === 'omit_endlist+delete_segments+temp_file+independent_segments'
            && in_array('-force_key_frames:v:0', $w68AbrArgv, true)
            && in_array('-force_key_frames:v:1', $w68AbrArgv, true),
        'w68 abr fast start per rendition'
    );
    // tee 分支：hls 从设备选项带 hls_init_time、flags 去掉 append_list，编码参数带 force_key_frames。
    $w68TeeBase = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#inputs.0.test.timecode false\n#outputs.0.name hls\n#outputs.0.type hls\n"
        . "#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w68-tee\n#outputs.0.segment 6\n#outputs.0.list 3\n"
        . "#outputs.1.name rtmp\n#outputs.1.type rtmp\n#outputs.1.profile h264-360\n#outputs.1.url rtmp://127.0.0.1/live/x\n";
    $w68TeeArgv = $planner->plan($loader->loadString($w68TeeBase, 'w68tee'), $context)->processes[0]->argv;
    $w68TeeSpec = (string)end($w68TeeArgv);
    check(
        str_contains($w68TeeSpec, 'hls_init_time=1')
            && str_contains($w68TeeSpec, 'hls_flags=omit_endlist+delete_segments+temp_file+independent_segments')
            && !str_contains($w68TeeSpec, 'append_list')
            && in_array('-force_key_frames', $w68TeeArgv, true),
        'w68 tee hls fast start',
        $w68TeeSpec
    );
    $w68TeeOffArgv = $planner->plan(
        $loader->loadString($w68TeeBase . "#hls.initTime off\n", 'w68teeoff'),
        $context
    )->processes[0]->argv;
    $w68TeeOffSpec = (string)end($w68TeeOffArgv);
    check(
        !str_contains($w68TeeOffSpec, 'hls_init_time=')
            && str_contains($w68TeeOffSpec, 'hls_flags=append_list+omit_endlist+delete_segments+temp_file+independent_segments')
            && !in_array('-force_key_frames', $w68TeeOffArgv, true),
        'w68 tee hls initTime off restores append_list'
    );
    // 显式 video.gop：保留用户 -g/-keyint_min，仍加首段关键帧；视频 copy 无法强制关键帧。
    $w68Params = $tmp . '/w68params';
    @mkdir($w68Params . '/withgop', 0700, true);
    @mkdir($w68Params . '/copy', 0700, true);
    file_put_contents($w68Params . '/withgop/v1.json', (string)json_encode([
        'video' => ['codec' => 'libx264', 'preset' => 'veryfast', 'gop' => 75, 'fps' => 25],
        'audio' => ['codec' => 'aac', 'bitrate' => '128k'],
    ], JSON_UNESCAPED_SLASHES));
    file_put_contents($w68Params . '/copy/v1.json', (string)json_encode([
        'video' => ['codec' => 'copy'],
        'audio' => ['codec' => 'copy'],
    ], JSON_UNESCAPED_SLASHES));
    $w68Ctx = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $w68Params, 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $w68GopArgv = $planner->plan(
        $loader->loadString(str_replace('h264-360', 'withgop', $w68Base), 'w68gop'),
        $w68Ctx
    )->processes[0]->argv;
    $w68GAt = array_search('-g', $w68GopArgv, true);
    $w68GkAt = array_search('-keyint_min', $w68GopArgv, true);
    check(
        $w68GAt !== false && (string)($w68GopArgv[$w68GAt + 1] ?? '') === '75'
            && $w68GkAt !== false && (string)($w68GopArgv[$w68GkAt + 1] ?? '') === '75'
            && in_array('-hls_init_time', $w68GopArgv, true)
            && in_array('-force_key_frames', $w68GopArgv, true),
        'w68 explicit video.gop preserved with initTime keyframes'
    );
    $w68CopyArgv = $planner->plan(
        $loader->loadString(str_replace('h264-360', 'copy', $w68Base), 'w68copy'),
        $w68Ctx
    )->processes[0]->argv;
    check(
        in_array('-hls_init_time', $w68CopyArgv, true)
            && !in_array('-force_key_frames', $w68CopyArgv, true),
        'w68 video copy cannot force keyframes'
    );

    // W70/T4-46：tmpfs 存储保护——配置校验、阈值动作、暂停/恢复、准入、界面与真实 tmpfs。
    $w70Base = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#inputs.0.test.timecode false\n#inputs.0.priority 10\n#outputs.0.name hls\n#outputs.0.type hls\n"
        . "#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w70-hls\n";
    $w70ErrorText = static function (\Throwable $e): string {
        if ($e instanceof \Streaming\Kernel\ConfigException) {
            return implode('; ', array_map(
                static fn ($err): string => (string)($err->field ?? '') . ': ' . (string)($err->message ?? ''),
                (array)$e->errors
            ));
        }
        return $e->getMessage();
    };
    $w70Err = '';
    try {
        $planner->plan($loader->loadString($w70Base . "#storage.type tmpfs\n", 'w70bad'), $context);
    } catch (\Throwable $e) {
        $w70Err = $w70ErrorText($e);
    }
    check(str_contains($w70Err, 'storage.maxBytes'), 'w70 tmpfs requires maxBytes', $w70Err);
    $w70BadAge = '';
    try {
        $planner->plan($loader->loadString($w70Base . "#storage.type tmpfs\n#storage.maxBytes 1048576\n#storage.maxAge 5x\n", 'w70age'), $context);
    } catch (\Throwable $e) {
        $w70BadAge = $w70ErrorText($e);
    }
    check(str_contains($w70BadAge, 'storage.maxAge'), 'w70 invalid maxAge rejected', $w70BadAge);
    $w70RelRoot = '';
    try {
        $planner->plan($loader->loadString($w70Base . "#storage.type tmpfs\n#storage.maxBytes 1048576\n#storage.root relative/path\n", 'w70rel'), $context);
    } catch (\Throwable $e) {
        $w70RelRoot = $w70ErrorText($e);
    }
    check(str_contains($w70RelRoot, 'storage.root'), 'w70 relative storage.root rejected', $w70RelRoot);
    $w70MissingRoot = '';
    try {
        $planner->plan($loader->loadString($w70Base . "#storage.type tmpfs\n#storage.maxBytes 1048576\n#storage.root {$tmp}/w70-missing-root\n", 'w70miss'), $context);
    } catch (\Throwable $e) {
        $w70MissingRoot = $w70ErrorText($e);
    }
    check(str_contains($w70MissingRoot, 'storage.root 目录不存在'), 'w70 missing storage.root rejected', $w70MissingRoot);

    @mkdir($tmp . '/w70-root', 0700, true);
    $w70Plan = $planner->plan($loader->loadString(
        $w70Base . "#storage.type tmpfs\n#storage.root {$tmp}/w70-root\n#storage.maxBytes 1048576\n#storage.maxAge 10m\n",
        'w70ok'
    ), $context);
    $w70Labels = $w70Plan->processes[0]->labels;
    check(
        ($w70Labels['storageType'] ?? '') === 'tmpfs'
            && ($w70Labels['storageMaxBytes'] ?? '') === '1048576'
            && ($w70Labels['storageMaxAge'] ?? '') === '600'
            && ($w70Labels['storageRoot'] ?? '') === $tmp . '/w70-root'
            && ($w70Labels['priority'] ?? '') === '10'
            && ($w70Plan->meta['storage']['type'] ?? '') === 'tmpfs'
            && (int)($w70Plan->meta['storage']['maxAge'] ?? 0) === 600,
        'w70 storage labels and plan meta'
    );
    $w70OffPlan = $planner->plan($loader->loadString($w70Base . "#storage.maxAge off\n", 'w70off'), $context);
    check(
        ($w70OffPlan->processes[0]->labels['storageMaxAge'] ?? '') === '0'
            && ($w70OffPlan->processes[0]->labels['storageType'] ?? '') === 'disk'
            && (int)($w70OffPlan->processes[0]->labels['storageMaxBytes'] ?? -1) === 0,
        'w70 default disk and maxAge off'
    );
    $w70DefArgv = $planner->plan($loader->loadString(
        "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
            . "#storage.type tmpfs\n#storage.root {$tmp}/w70-root\n#storage.maxBytes 1048576\n",
        'w70defpath'
    ), $context)->processes[0]->argv;
    $w70DefUnderRoot = false;
    foreach ($w70DefArgv as $arg) {
        if (is_string($arg) && str_starts_with($arg, $tmp . '/w70-root/')) {
            $w70DefUnderRoot = true;
            break;
        }
    }
    check($w70DefUnderRoot, 'w70 default output path under storage.root');
    $w70Fs = \Streaming\Infrastructure\StorageGuard::fsType($tmp);
    if ($w70Fs !== null && $w70Fs !== 'tmpfs') {
        $w70WarnCodes = array_column((array)($w70Plan->meta['warnings'] ?? []), 'code');
        check(in_array('storage.not_tmpfs', $w70WarnCodes, true), 'w70 non-tmpfs mount warning', implode(',', $w70WarnCodes));
    } else {
        check(true, 'w70 non-tmpfs mount warning (linux /proc/mounts only)');
    }
    // 容量估算与准入公式：capacity = floor(总量 × 90% / 每频道配额)。
    check(
        \Streaming\Infrastructure\StorageGuard::capacity(32 * 1024 * 1024, 20 * 1024 * 1024) === 1
            && \Streaming\Infrastructure\StorageGuard::capacity(1000, 100) === 9
            && \Streaming\Infrastructure\StorageGuard::capacity(1000, 0) === 0
            && \Streaming\Infrastructure\StorageGuard::level(0.79) === 'ok'
            && \Streaming\Infrastructure\StorageGuard::level(0.80) === 'warn'
            && \Streaming\Infrastructure\StorageGuard::level(0.90) === 'high'
            && \Streaming\Infrastructure\StorageGuard::level(0.95) === 'emergency',
        'w70 capacity formula and 80/90/95 levels'
    );
    $w70AdmitOk = \Streaming\Infrastructure\StorageGuard::admit(1000, 100, 200, 3);
    $w70AdmitFull = \Streaming\Infrastructure\StorageGuard::admit(1000, 100, 200, 4);
    $w70AdmitHot = \Streaming\Infrastructure\StorageGuard::admit(1000, 960, 200, 0);
    check(
        $w70AdmitOk['ok'] === true && $w70AdmitFull['ok'] === false
            && str_contains($w70AdmitFull['reason'], '容量不足'),
        'w70 admission capacity limit'
    );
    check(
        $w70AdmitHot['ok'] === false && str_contains($w70AdmitHot['reason'], '95%'),
        'w70 admission emergency threshold'
    );

    // 阈值动作（注入假 statvfs 探针，跨平台可测）：80 预警 / 90 清理 / 95 暂停 / 回落恢复。
    $w70Store = StateStore::open($tmp . '/w70.sqlite');
    $w70FsDir = $tmp . '/w70-fs';
    @mkdir($w70FsDir . '/ch1/preview', 0700, true);
    @mkdir($w70FsDir . '/ch2', 0700, true);
    file_put_contents($w70FsDir . '/ch1/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nseg3.ts\n");
    foreach (['seg1', 'seg2', 'seg3'] as $w70Seg) {
        file_put_contents($w70FsDir . '/ch1/' . $w70Seg . '.ts', str_repeat('a', 100));
        @touch($w70FsDir . '/ch1/' . $w70Seg . '.ts', time() - 120);
    }
    file_put_contents($w70FsDir . '/ch1/seg4.ts', str_repeat('b', 100)); // 最新切片
    @touch($w70FsDir . '/ch1/seg4.ts', time() - 100);
    file_put_contents($w70FsDir . '/ch1/preview/old.jpg', 'jpg');
    @touch($w70FsDir . '/ch1/preview/old.jpg', time() - 7200);
    file_put_contents($w70FsDir . '/ch1/preview/sprite.jpg', 'sprite');
    @touch($w70FsDir . '/ch1/preview/sprite.jpg', time() - 7200);
    file_put_contents($w70FsDir . '/ch2/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nseg1.ts\n");
    file_put_contents($w70FsDir . '/ch2/seg1.ts', str_repeat('c', 100));
    @touch($w70FsDir . '/ch2/seg1.ts', time() - 120);
    $w70State = ['ratio' => 0.82];
    $w70UsageProbe = static function (string $dir) use (&$w70State): array {
        $total = 1000000;
        $used = (int)round($total * $w70State['ratio']);
        return ['total' => $total, 'used' => $used, 'free' => $total - $used, 'ratio' => $used / $total, 'mount' => '/dev/shm/w70test'];
    };
    $w70FsProbe = static fn (string $dir): string => 'tmpfs';
    $w70Cleanup = new \Streaming\Infrastructure\CleanupManager($w70Store, $w70UsageProbe, $w70FsProbe);
    $w70Store->upsertChannel('ch1', 'transcode', 'd', false);
    $w70Store->upsertChannel('ch2', 'transcode', 'd', false);
    $w70Store->upsertTask('ch1:main', 'ch1', 'main', 'on', 'h');
    $w70Store->updateTask('ch1:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $w70FsDir . '/ch1',
        'storage_type' => 'tmpfs', 'storage_max_bytes' => 500000, 'storage_max_age' => 3600, 'priority' => 20,
    ]);
    $w70Store->upsertTask('ch2:main', 'ch2', 'main', 'on', 'h');
    $w70Store->updateTask('ch2:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $w70FsDir . '/ch2',
        'storage_type' => 'tmpfs', 'storage_max_bytes' => 500000, 'storage_max_age' => 0, 'priority' => 5,
    ]);
    $w70Guard80 = $w70Cleanup->guardTmpfs();
    $w70Kinds = static fn (): array => array_column($w70Store->listEvents(null, 300), 'kind');
    check(
        $w70Guard80['warned'] >= 2 && in_array('storage.warn', $w70Kinds(), true)
            && $w70Guard80['cleaned'] === 0 && is_file($w70FsDir . '/ch1/seg1.ts'),
        'w70 80% warns without deleting',
        (string)json_encode($w70Guard80)
    );
    $w70State['ratio'] = 0.91;
    $w70Guard90 = $w70Cleanup->guardTmpfs();
    check(
        $w70Guard90['cleaned'] === 3 && !is_file($w70FsDir . '/ch1/seg1.ts')
            && !is_file($w70FsDir . '/ch1/seg2.ts') && !is_file($w70FsDir . '/ch1/preview/old.jpg'),
        'w70 90% cleans unreferenced old files',
        (string)json_encode($w70Guard90)
    );
    check(
        is_file($w70FsDir . '/ch1/seg3.ts') && is_file($w70FsDir . '/ch1/seg4.ts')
            && is_file($w70FsDir . '/ch1/playlist.m3u8') && is_file($w70FsDir . '/ch1/preview/sprite.jpg')
            && is_file($w70FsDir . '/ch2/seg1.ts') && is_file($w70FsDir . '/ch2/playlist.m3u8'),
        'w70 90% keeps playlist, referenced, newest, sprite and other channels'
    );
    check(
        in_array('storage.cleaned', $w70Kinds(), true) && in_array('storage.high', $w70Kinds(), true)
            && $w70Guard90['paused'] === [],
        'w70 90% emits cleaned and high events'
    );
    $w70State['ratio'] = 0.96;
    $w70Guard95 = $w70Cleanup->guardTmpfs();
    $w70PausedCh2 = $w70Store->getChannel('ch2');
    $w70PausedCh1 = $w70Store->getChannel('ch1');
    check(
        $w70Guard95['paused'] === ['ch2'] && (int)($w70PausedCh2['storage_paused'] ?? 0) === 1
            && (int)($w70PausedCh1['storage_paused'] ?? 0) === 0
            && in_array('storage.emergency', $w70Kinds(), true) && in_array('storage.pause', $w70Kinds(), true),
        'w70 95% pauses lowest priority channel with emergency event',
        (string)json_encode($w70Guard95['paused'])
    );
    $w70State['ratio'] = 0.85;
    $w70GuardRecover = $w70Cleanup->guardTmpfs();
    $w70RecoveredCh2 = $w70Store->getChannel('ch2');
    check(
        $w70GuardRecover['resumed'] === ['ch2'] && (int)($w70RecoveredCh2['storage_paused'] ?? 1) === 0
            && in_array('storage.resume', $w70Kinds(), true),
        'w70 recovery below 90% resumes paused channel'
    );
    $w70GuardAgain = $w70Cleanup->guardTmpfs();
    check($w70GuardAgain['resumed'] === [] && $w70GuardAgain['paused'] === [], 'w70 guard idempotent after recovery');

    // 配置保存校验与准入（真实控制面 + 独立 tvlist 目录）。
    $w70RecDir = $tmp . '/w70rec';
    @mkdir($w70RecDir . '/tvlist', 0700, true);
    @mkdir($w70RecDir . '/media', 0700, true);
    @mkdir($w70RecDir . '/logs', 0700, true);
    $w70RecStore = StateStore::open($w70RecDir . '/state.sqlite');
    $w70RecCtx = new RuntimeContext(
        root: $root,
        paths: [
            'config' => $root . '/config',
            'encoding_params' => $root . '/config/encoding-params',
            'tvlist' => $w70RecDir . '/tvlist',
            'logs' => $w70RecDir . '/logs',
            'media' => $w70RecDir . '/media',
            'state' => $w70RecDir . '/state.sqlite',
            'socket' => '',
        ],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
    );
    $w70RecSup = new Supervisor($w70RecStore, new ProcessBackend($w70RecDir . '/logs', $w70RecDir . '/media'));
    $w70RecEngine = new \Streaming\Kernel\ReconcileEngine(
        store: $w70RecStore,
        loader: new ConfigLoader(),
        planner: $planner,
        preflight: new PreflightRunner(),
        supervisor: $w70RecSup,
        context: $w70RecCtx,
        tvlistDir: $w70RecDir . '/tvlist',
        skipPreflight: true,
    );
    $w70RecConfig = [
        'paths' => [
            'root' => $root,
            'config' => $root . '/config',
            'encoding_params' => $root . '/config/encoding-params',
            'tvlist' => $w70RecDir . '/tvlist',
            'logs' => $w70RecDir . '/logs',
            'media' => $w70RecDir . '/media',
            'state' => $w70RecDir . '/state.sqlite',
            'socket' => '',
        ],
        'ffmpeg' => PHP_BINARY,
        'ffprobe' => PHP_BINARY,
        'control' => ['listen' => 'tcp://127.0.0.1:19998'],
        'runtime' => ['tick_ms' => 1000, 'lease_ttl' => 5, 'max_spawn_per_cycle' => 0],
    ];
    $w70RecServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19998',
        $w70RecStore,
        $w70RecEngine,
        $w70RecSup,
        $w70RecCtx,
        $w70RecConfig,
        null,
        null,
    );
    $w70Save = static function (string $requestId, string $channel, string $raw) use ($w70RecServer): array {
        return $w70RecServer->handle([
            'request_id' => $requestId,
            'actor' => 'test',
            'action' => 'config.save',
            'payload' => ['channel' => $channel, 'raw' => $raw, 'if_digest' => '', 'channel_id' => ''],
        ]);
    };
    $w70Head = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n";
    $w70SaveNoMax = $w70Save('w70-nomax', 'w70nomax', $w70Head . "#outputs.0.path {$w70RecDir}/media/b\n#storage.type tmpfs\n");
    check(
        ($w70SaveNoMax['ok'] ?? true) === false && ($w70SaveNoMax['code'] ?? '') === 'config.invalid'
            && ($w70SaveNoMax['status'] ?? 0) === 422
            && str_contains((string)($w70SaveNoMax['message'] ?? ''), 'storage.maxBytes')
            && !is_file($w70RecDir . '/tvlist/w70nomax.tvlist'),
        'w70 save tmpfs without maxBytes rejected 422',
        (string)($w70SaveNoMax['message'] ?? '')
    );
    $w70TmpfsRaw = $w70Head . "#outputs.0.path {$w70RecDir}/media/a\n#storage.type tmpfs\n"
        . "#storage.maxBytes 1048576\n#storage.root {$tmp}/w70-root\n";
    $w70SaveOk = $w70Save('w70-ok', 'w70ok1', $w70TmpfsRaw);
    check(
        ($w70SaveOk['ok'] ?? false) === true && is_file($w70RecDir . '/tvlist/w70ok1.tvlist'),
        'w70 save tmpfs with quota accepted',
        (string)($w70SaveOk['message'] ?? '')
    );
    $w70HugeRaw = $w70Head . "#outputs.0.path {$w70RecDir}/media/c\n#storage.type tmpfs\n"
        . "#storage.root {$tmp}/w70-root\n#storage.maxBytes 1000000000000000\n";
    $w70SaveFull = $w70Save('w70-full', 'w70full', $w70HugeRaw);
    check(
        ($w70SaveFull['ok'] ?? true) === false && ($w70SaveFull['code'] ?? '') === 'config.invalid'
            && str_contains((string)($w70SaveFull['message'] ?? ''), '容量不足')
            && !is_file($w70RecDir . '/tvlist/w70full.tvlist'),
        'w70 create rejected when tmpfs capacity admission fails',
        (string)($w70SaveFull['message'] ?? '')
    );
    $w70SaveEdit = $w70Save('w70-edit', 'w70ok1', $w70HugeRaw);
    check(
        ($w70SaveEdit['ok'] ?? false) === true,
        'w70 existing channel edit not blocked by admission',
        (string)($w70SaveEdit['message'] ?? '')
    );

    // 已暂停频道：reconcile 不拉起，状态保持 PAUSED。
    $w70PauseRaw = "#type transcode\n#enabled true\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#inputs.0.test.timecode false\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$w70RecDir}/media/p\n";
    $w70PauseDigest = (new ConfigLoader())->loadString($w70PauseRaw, 'w70p')->digest;
    file_put_contents($w70RecDir . '/tvlist/w70p.tvlist', $w70PauseRaw);
    $w70RecStore->upsertChannel('w70p', 'transcode', $w70PauseDigest, true);
    $w70RecStore->setStoragePaused('w70p', true);
    $w70PauseSummary = $w70RecEngine->reconcileOnce(1);
    $w70PauseRow = $w70RecStore->getChannel('w70p');
    check(
        ($w70PauseRow['observed_state'] ?? '') === 'PAUSED' && $w70RecStore->getTask('w70p:main') === null,
        'w70 paused channel not spawned by reconcile',
        (string)json_encode($w70PauseSummary)
    );

    // 系统页内存盘卡片与向导存储字段。
    $w70SysHtml = \Streaming\Http\View::system([
        'state' => ['channels' => 0, 'tasks' => 0, 'integrity' => 'ok', 'lease' => null],
        'capabilities' => ['available' => false],
        'listen' => 'tcp://127.0.0.1:18199',
        'paths' => ['root' => '/x'],
        'runtime' => ['tick_ms' => 1000],
        'storage' => [[
            'mount' => '/dev/shm/live', 'fstype' => 'tmpfs', 'total' => 33554432, 'used' => 17179869,
            'free' => 16374563, 'ratio' => 0.512, 'level' => 'ok', 'channels' => 1, 'capacity' => 2,
            'maxBytes' => 16777216, 'paused_channels' => 0,
        ]],
    ], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(
        str_contains($w70SysHtml, '内存盘存储保护') && str_contains($w70SysHtml, '/dev/shm/live')
            && str_contains($w70SysHtml, '51.2%') && str_contains($w70SysHtml, '1 / 2'),
        'w70 system page storage card'
    );
    $w70NewHtml = \Streaming\Http\View::newChannel(['csrf' => 'c', 'user' => 'admin', 'online' => true, 'media' => $tmp . '/media-root', 'advanced' => true]);
    check(
        str_contains($w70NewHtml, 'wiz-storage-type') && str_contains($w70NewHtml, 'wiz-storage-max-bytes')
            && str_contains($w70NewHtml, 'wiz-storage-max-age') && str_contains($w70NewHtml, 'wiz-storage-root')
            && str_contains($w70NewHtml, '"storage"'),
        'w70 wizard storage fields'
    );
    $w70EditHtml = \Streaming\Http\View::editChannel('w70edit', [
        'raw' => "#type transcode\n#storage.type tmpfs\n#storage.root /dev/shm/live\n#storage.maxBytes 1048576\n#storage.maxAge 10m\n",
        'digest' => 'd',
        'channel_id' => 'w70edit',
    ], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(str_contains($w70EditHtml, '"type":"tmpfs"') && str_contains($w70EditHtml, '"maxAge":"10m"'), 'w70 wizard edit fills storage');
    $w70AppJs = (string)@file_get_contents($root . '/public/assets/app.js');
    check(str_contains($w70AppJs, 'wiz-storage-type') && str_contains($w70AppJs, '#storage.maxBytes'), 'w70 wizard js emits storage keys');
    check(
        (string)(new \ReflectionMethod(\Streaming\Infrastructure\CleanupManager::class, 'guardTmpfs'))->getName() === 'guardTmpfs'
            && str_contains((string)@file_get_contents($root . '/bin/transcoderd'), 'guardTmpfs()'),
        'w70 storage.hot runs guardTmpfs'
    );

    // 真实 tmpfs（Linux 专属，root 可挂载时执行）：80/90/95% 阈值、清理、暂停与恢复。
    if (DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm') && function_exists('exec')) {
        $w70Mnt = '/dev/shm/tva-w70-' . getmypid();
        @mkdir($w70Mnt, 0700, true);
        $w70MountRc = 1;
        $w70MountOut = [];
        @exec('mount -t tmpfs -o size=16M tmpfs ' . escapeshellarg($w70Mnt) . ' 2>/dev/null', $w70MountOut, $w70MountRc);
        if ($w70MountRc === 0) {
            try {
                // 允许符号链接指向内存盘子目录（storage.root 可写/可判断为 tmpfs）。
                $w70Link = $tmp . '/w70-tmpfs-link';
                @unlink($w70Link);
                @symlink($w70Mnt, $w70Link);
                $w70LinkPlan = null;
                try {
                    $w70LinkPlan = $planner->plan($loader->loadString(
                        "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
                            . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n"
                            . "#storage.type tmpfs\n#storage.root {$w70Link}\n#storage.maxBytes 1048576\n",
                        'w70link'
                    ), $context);
                } catch (\Throwable $e) {
                    $w70LinkPlan = null;
                }
                check(
                    is_link($w70Link) && $w70LinkPlan !== null
                        && \Streaming\Infrastructure\StorageGuard::isTmpfs($w70Link) === true
                        && ($w70LinkPlan->processes[0]->labels['storageRoot'] ?? '') === $w70Link,
                    'w70 symlink to tmpfs accepted as storage.root'
                );
                $w70RealStore = StateStore::open($tmp . '/w70real.sqlite');
                $w70RealDir = $w70Mnt . '/hls';
                @mkdir($w70RealDir, 0700, true);
                $w70RealCleanup = new \Streaming\Infrastructure\CleanupManager($w70RealStore);
                $w70RealStore->upsertChannel('rt', 'transcode', 'd', false);
                $w70RealStore->upsertTask('rt:main', 'rt', 'main', 'on', 'h');
                $w70RealStore->updateTask('rt:main', [
                    'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $w70RealDir,
                    'storage_type' => 'tmpfs', 'storage_max_bytes' => 10 * 1024 * 1024, 'priority' => 10,
                ]);
                $w70Total = (int)@disk_total_space($w70Mnt);
                $w70Used = static function () use ($w70Mnt): int {
                    return (int)@disk_total_space($w70Mnt) - (int)@disk_free_space($w70Mnt);
                };
                file_put_contents($w70RealDir . '/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nnew.ts\n");
                file_put_contents($w70RealDir . '/new.ts', str_repeat('n', 2 * 1024 * 1024));
                file_put_contents($w70RealDir . '/old1.ts', str_repeat('o', 2 * 1024 * 1024));
                @touch($w70RealDir . '/old1.ts', time() - 120);
                $w70Need80 = (int)floor($w70Total * 0.84) - $w70Used();
                if ($w70Need80 > 0) {
                    file_put_contents($w70RealDir . '/filler.dat', str_repeat('f', $w70Need80));
                    @touch($w70RealDir . '/filler.dat', time() - 30);
                }
                $w70Real80 = $w70RealCleanup->guardTmpfs();
                $w70RealKinds = array_column($w70RealStore->listEvents(null, 300), 'kind');
                check(
                    $w70Real80['warned'] >= 1 && in_array('storage.warn', $w70RealKinds, true)
                        && is_file($w70RealDir . '/filler.dat') && is_file($w70RealDir . '/old1.ts'),
                    'w70 real tmpfs 80% warns',
                    sprintf('ratio=%.3f used=%d total=%d warned=%d', $w70Used() / max(1, $w70Total), $w70Used(), $w70Total, (int)$w70Real80['warned'])
                );
                $w70Need90 = (int)floor($w70Total * 0.93) - $w70Used();
                if ($w70Need90 > 0) {
                    file_put_contents($w70RealDir . '/extra.ts', str_repeat('e', $w70Need90));
                    @touch($w70RealDir . '/extra.ts', time() - 30);
                }
                $w70Real90 = $w70RealCleanup->guardTmpfs();
                check(
                    $w70Real90['cleaned'] > 0 && !is_file($w70RealDir . '/old1.ts')
                        && is_file($w70RealDir . '/new.ts') && is_file($w70RealDir . '/playlist.m3u8')
                        && ($w70Used() / max(1, $w70Total)) < 0.90,
                    'w70 real tmpfs 90% cleans old unreferenced files',
                    sprintf('cleaned=%d ratio=%.3f', (int)$w70Real90['cleaned'], $w70Used() / max(1, $w70Total))
                );
                // 受保护数据占满到 ≥95%：清理无候选 → 暂停频道；删掉大文件回落后恢复。
                @unlink($w70RealDir . '/extra.ts');
                @unlink($w70RealDir . '/filler.dat');
                $w70CanFree = (int)@disk_free_space($w70Mnt);
                $w70BigSize = (int)floor($w70Total * 0.96) - $w70Used();
                if ($w70BigSize > 0 && $w70BigSize < $w70CanFree) {
                    file_put_contents($w70RealDir . '/big.ts', str_repeat('b', $w70BigSize));
                    @touch($w70RealDir . '/big.ts', time() - 120);
                    file_put_contents($w70RealDir . '/playlist.m3u8', "#EXTM3U\n#EXTINF:2,\nbig.ts\n#EXTINF:2,\nnew.ts\n");
                }
                $w70Real95 = $w70RealCleanup->guardTmpfs();
                $w70RealRow = $w70RealStore->getChannel('rt');
                check(
                    $w70Real95['paused'] === ['rt'] && (int)($w70RealRow['storage_paused'] ?? 0) === 1
                        && in_array('storage.pause', array_column($w70RealStore->listEvents(null, 300), 'kind'), true),
                    'w70 real tmpfs 95% pauses channel',
                    sprintf('ratio=%.3f paused=%s', $w70Used() / max(1, $w70Total), implode(',', (array)$w70Real95['paused']))
                );
                @unlink($w70RealDir . '/big.ts');
                $w70RealResume = $w70RealCleanup->guardTmpfs();
                $w70RealRow2 = $w70RealStore->getChannel('rt');
                check(
                    $w70RealResume['resumed'] === ['rt'] && (int)($w70RealRow2['storage_paused'] ?? 1) === 0
                        && in_array('storage.resume', array_column($w70RealStore->listEvents(null, 300), 'kind'), true),
                    'w70 real tmpfs recovery resumes channel',
                    sprintf('ratio=%.3f', $w70Used() / max(1, $w70Total))
                );
            } finally {
                @exec('umount ' . escapeshellarg($w70Mnt) . ' 2>/dev/null');
                @rmdir($w70Mnt);
            }
        } else {
            check(true, 'w70 real tmpfs tests skipped (tmpfs mount unavailable)');
        }
    } else {
        check(true, 'w70 real tmpfs tests (linux only)');
    }

    // W74-A（T4-85/86/89/90/91）：描述字段、服务基本视图数据、更新历史采集与保留、简单/高级模式界面。
    $w74Loader = new ConfigLoader();
    $w74A = $w74Loader->loadString("#type transcode\n#description hello world\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n", 'w74a');
    $w74B = $w74Loader->loadString("#type transcode\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n", 'w74a');
    check(
        $w74A->get('description') === 'hello world' && $w74A->digest === $w74B->digest,
        'w74 description parsed and excluded from digest'
    );
    $w74C = $w74Loader->loadString("#type transcode\n#description 123\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n", 'w74a');
    check($w74C->get('description') === '123', 'w74 numeric-looking description kept as string');
    // 中文描述含 0x85 字节（如「配」）：不能按 Unicode 换行符 \R 拆行（会拆出伪输入行）。
    $w74Cn = $w74Loader->loadString("#type transcode\n#description 快速配置验收\n#inputs.0.url rtsp://x\n#outputs.0.type hls\n", 'w74cn');
    check(
        $w74Cn->get('description') === '快速配置验收' && count((array)$w74Cn->get('inputs', [])) === 1,
        'w74 chinese description does not split config lines'
    );
    $w74Err = '';
    try {
        $planner->plan($loader->loadString(
            "#type transcode\n#inputs.0.kind test\n#inputs.0.test.pattern color\n#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w74-hls\n#description " . str_repeat('长', 201) . "\n",
            'w74long'
        ), $context);
    } catch (\Throwable $e) {
        $w74Err = $e->getMessage();
    }
    check(str_contains($w74Err, 'description'), 'w74 description over 200 rejected', $w74Err);

    // StreamSummary：切片/缓存/更新三组真实数据与状态门槛（normal/slow/bad/stalled/stopped/paused）。
    $w74Dir = $tmp . '/w74-hls';
    @mkdir($w74Dir, 0700, true);
    $w74Now = time();
    $w74Playlist = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:2\n#EXT-X-MEDIA-SEQUENCE:100\n#EXTINF:2.000000,\nseg100.ts\n#EXTINF:2.000000,\nseg101.ts\n";
    file_put_contents($w74Dir . '/playlist.m3u8', $w74Playlist);
    foreach (['seg100', 'seg101'] as $w74Seg) {
        file_put_contents($w74Dir . '/' . $w74Seg . '.ts', str_repeat('s', 1000));
    }
    file_put_contents($w74Dir . '/init.mp4', 'init');
    @mkdir($w74Dir . '/preview', 0700, true);
    file_put_contents($w74Dir . '/preview/p1.jpg', str_repeat('p', 500)); // 不计入输出占用
    @touch($w74Dir . '/playlist.m3u8', $w74Now - 1);
    @touch($w74Dir . '/seg100.ts', $w74Now - 3);
    @touch($w74Dir . '/seg101.ts', $w74Now - 1);
    $w74CfgData = ['outputs' => [['name' => 'hls', 'type' => 'hls', 'path' => $w74Dir, 'profile' => 'h264-360', 'segment' => 2]], 'storage' => ['type' => 'disk', 'maxBytes' => 0]];
    $w74Summary = \Streaming\Kernel\StreamSummary::build($w74CfgData, null, 'RUNNING', false, $w74Now);
    check(
        ($w74Summary['slices']['available'] ?? false) === true
            && (int)$w74Summary['slices']['entries'] === 2
            && (float)$w74Summary['slices']['target_duration'] === 2.0
            && (float)$w74Summary['slices']['actual_duration'] === 2.0
            && (int)$w74Summary['slices']['latest_seq'] === 101
            && (float)$w74Summary['slices']['window_seconds'] === 4.0,
        'w74 service summary slices from playlist',
        (string)json_encode($w74Summary['slices'])
    );
    $w74CacheKind = (string)($w74Summary['cache']['kind'] ?? '');
    check(
        (int)$w74Summary['cache']['bytes'] === strlen($w74Playlist) + 2000 + 4
            && $w74Summary['cache']['quota'] === null
            && in_array($w74CacheKind, ['disk', 'memory'], true)
            && ($w74CacheKind !== 'memory' || (isset($w74Summary['cache']['mount'], $w74Summary['cache']['protection']) && $w74Summary['cache']['protection'] !== 'unknown'))
            && ($w74Summary['update']['state'] ?? '') === 'normal',
        'w74 service summary cache bytes (without preview) and normal update',
        (string)json_encode(['cache' => $w74Summary['cache'], 'update' => $w74Summary['update']])
    );
    foreach ([[3, 'slow'], [5, 'bad'], [7, 'stalled']] as $w74Case) {
        [$w74AgeSec, $w74ExpectState] = $w74Case;
        @touch($w74Dir . '/playlist.m3u8', $w74Now - $w74AgeSec);
        @touch($w74Dir . '/seg101.ts', $w74Now - $w74AgeSec);
        $w74AgeSummary = \Streaming\Kernel\StreamSummary::build($w74CfgData, null, 'RUNNING', false, $w74Now);
        check(
            ($w74AgeSummary['update']['state'] ?? '') === $w74ExpectState,
            'w74 update state ' . $w74ExpectState . ' at ' . $w74AgeSec . 's',
            (string)json_encode($w74AgeSummary['update'])
        );
    }
    $w74Stopped = \Streaming\Kernel\StreamSummary::build($w74CfgData, null, 'STOPPED', false, $w74Now);
    $w74Paused = \Streaming\Kernel\StreamSummary::build($w74CfgData, null, 'RUNNING', true, $w74Now);
    check(
        ($w74Stopped['update']['state'] ?? '') === 'stopped'
            && ($w74Paused['update']['state'] ?? '') === 'paused',
        'w74 stopped and paused update states'
    );

    // StreamHistoryCollector：首采样、切片/列表更新合并、停更 anomaly + 10s 采样、事件映射、24h/500 条保留。
    $w74RecDir = $tmp . '/w74rec';
    @mkdir($w74RecDir . '/tvlist', 0700, true);
    $w74RecOut = $w74RecDir . '/out';
    @mkdir($w74RecOut, 0700, true);
    file_put_contents($w74RecOut . '/playlist.m3u8', "#EXTM3U\n#EXT-X-TARGETDURATION:2\n#EXT-X-MEDIA-SEQUENCE:1\n#EXTINF:2.0,\nseg1.ts\n");
    file_put_contents($w74RecOut . '/seg1.ts', str_repeat('x', 500));
    @touch($w74RecOut . '/playlist.m3u8', time());
    @touch($w74RecOut . '/seg1.ts', time());
    file_put_contents(
        $w74RecDir . '/tvlist/w74c.tvlist',
        "#type transcode\n#inputs.0.url rtsp://127.0.0.1/live/z\n#outputs.0.name hls\n#outputs.0.type hls\n"
            . "#outputs.0.profile h264-360\n#outputs.0.path {$w74RecOut}\n#outputs.0.segment 2\n"
    );
    $w74RecStore = StateStore::open($w74RecDir . '/state.sqlite');
    $w74RecStore->upsertChannel('w74c', 'transcode', 'd', true);
    $w74RecStore->setObservedState('w74c', 'RUNNING');
    $w74RecStore->upsertTask('w74c:main', 'w74c', 'main', 'on', 'h');
    $w74RecStore->updateTask('w74c:main', ['state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $w74RecOut]);
    $w74Collector = new \Streaming\Kernel\StreamHistoryCollector($w74RecStore, new ConfigLoader(), $w74RecDir . '/tvlist');
    $w74Collector->collect();
    $w74Hist1 = $w74RecStore->listUpdateHistory('w74c', 50);
    check(
        count($w74Hist1) === 1 && ($w74Hist1[0]['kind'] ?? '') === 'sample'
            && (int)($w74Hist1[0]['latest_seq'] ?? 0) === 1 && (int)($w74Hist1[0]['cache_bytes'] ?? 0) > 0,
        'w74 history first sample written',
        (string)json_encode($w74Hist1)
    );
    file_put_contents($w74RecOut . '/seg2.ts', str_repeat('y', 500));
    file_put_contents($w74RecOut . '/playlist.m3u8', "#EXTM3U\n#EXT-X-TARGETDURATION:2\n#EXT-X-MEDIA-SEQUENCE:1\n#EXTINF:2.0,\nseg1.ts\n#EXTINF:2.0,\nseg2.ts\n");
    @touch($w74RecOut . '/playlist.m3u8', time());
    @touch($w74RecOut . '/seg2.ts', time());
    $w74Collector->collect();
    @touch($w74RecOut . '/playlist.m3u8', time() + 1);
    $w74Collector->collect();
    $w74Hist2 = $w74RecStore->listUpdateHistory('w74c', 50);
    $w74Kinds2 = array_column($w74Hist2, 'kind');
    check(
        in_array('segment', $w74Kinds2, true) && in_array('playlist', $w74Kinds2, true),
        'w74 history segment and playlist updates collected',
        implode(',', $w74Kinds2)
    );
    $w74Base = time() + 5;
    @touch($w74RecOut . '/playlist.m3u8', $w74Base - 7);
    @touch($w74RecOut . '/seg2.ts', $w74Base - 7);
    $w74Collector->collect($w74Base);
    $w74Collector->collect($w74Base + 2);
    $w74Collector->collect($w74Base + 11);
    $w74Hist3 = $w74RecStore->listUpdateHistory('w74c', 100);
    $w74Anomaly = array_values(array_filter($w74Hist3, static fn (array $r): bool => ($r['kind'] ?? '') === 'anomaly'));
    $w74Samples = array_values(array_filter($w74Hist3, static fn (array $r): bool => ($r['kind'] ?? '') === 'sample' && ($r['note'] ?? '') === '停更采样'));
    check(
        count($w74Anomaly) === 1 && ($w74Anomaly[0]['status'] ?? '') === 'stalled' && count($w74Samples) === 1,
        'w74 history anomaly then 10s stall sampling',
        'anomaly=' . count($w74Anomaly) . ' samples=' . count($w74Samples)
    );
    $w74RecStore->addEvent('w74c:main', 'w74c', 'task.started', 'PENDING', 'RUNNING', null, 'main');
    $w74RecStore->addEvent(null, 'w74c', 'storage.cleaned', null, null, 'storage.cleaned', 'deleted=1');
    $w74RecStore->addEvent(null, 'w74c', 'storage.pause', null, 'PAUSED', 'emergency', 'ratio=96%');
    $w74RecStore->addEvent(null, 'w74c', 'storage.resume', 'PAUSED', 'STOPPED', 'recovered', 'ratio=10%');
    $w74RecStore->addEvent(null, 'w74c', 'source.switch', 'HEALTHY', 'HEALTHY', 'source_dead', 'from=a to=b');
    $w74Collector->collect($w74Base + 20);
    $w74EventKinds = array_column($w74RecStore->listUpdateHistory('w74c', 200), 'kind');
    check(
        array_diff(['restart', 'cleanup', 'pause', 'resume', 'source.switch'], $w74EventKinds) === [],
        'w74 history maps events to restart/cleanup/pause/resume/source.switch',
        implode(',', array_unique($w74EventKinds))
    );
    $w74RecStore->addEvent(null, 'w74c', 'config.applied', null, 'STOPPED', 'control', 'restart with new digest');
    $w74Collector->collect($w74Base + 30);
    $w74Notes = implode("\n", array_column($w74RecStore->listUpdateHistory('w74c', 100), 'note'));
    check(
        !str_contains($w74Notes, 'digest') && !str_contains($w74Notes, 'deleted='),
        'w74 history notes hide technical digest/detail text',
        $w74Notes
    );
    for ($w74I = 0; $w74I < 505; $w74I++) {
        $w74RecStore->addUpdateHistory('w74c', $w74Base + 100 + $w74I, 'sample', ['status' => 'normal']);
    }
    $w74RecStore->addUpdateHistory('w74c', $w74Base - 90000, 'sample', ['status' => 'normal']);
    $w74Pruned = $w74RecStore->pruneUpdateHistory('w74c', 86400, 500, $w74Base + 1000);
    $w74After = $w74RecStore->listUpdateHistory('w74c', 500);
    $w74Stats = $w74RecStore->updateHistoryStats('w74c');
    check(
        count($w74After) === 500 && $w74Pruned >= 6
            && (int)($w74Stats['retained_since'] ?? 0) >= $w74Base + 100 + 4,
        'w74 history retention keeps 24h and 500 rows',
        'count=' . count($w74After) . ' pruned=' . $w74Pruned . ' since=' . (int)($w74Stats['retained_since'] ?? 0)
    );
    $w74Page = $w74RecStore->listUpdateHistory('w74c', 10, null, 'sample', 0);
    $w74Since = $w74RecStore->listUpdateHistory('w74c', 50, $w74Base + 500);
    check(
        count($w74Page) === 10 && array_unique(array_column($w74Page, 'kind')) === ['sample']
            && $w74Since !== [] && min(array_column($w74Since, 'at')) >= $w74Base + 500,
        'w74 history pagination and kind/since filters'
    );

    // 界面：快速配置（5 项为默认）、展开高级配置带入 5 项、简单/高级模式、列表列、详情基本视图与快速修改。
    $w74Ctx = [
        'csrf' => 'c', 'user' => 'admin', 'online' => true, 'media' => $tmp . '/media-root',
        'profiles' => [['name' => 'h264-360', 'latest' => 1], ['name' => 'h264-720', 'latest' => 1]],
    ];
    $w74QuickHtml = \Streaming\Http\View::newChannel($w74Ctx);
    check(
        str_contains($w74QuickHtml, 'quick-create-form') && str_contains($w74QuickHtml, 'id="new-channel-url"')
            && str_contains($w74QuickHtml, 'id="new-channel-profile"') && str_contains($w74QuickHtml, 'id="new-channel-desc"')
            && str_contains($w74QuickHtml, 'quick-expand-advanced') && str_contains($w74QuickHtml, 'h264-360')
            && !str_contains($w74QuickHtml, 'wizard-pane'),
        'w74 quick config is default new-channel page (5 fields)'
    );
    // 2026-12-24：描述紧跟频道名（整行）→ 频道 ID → 输入地址 → 编码配置；频道名下方有规则提示。
    $quickNamePos = strpos($w74QuickHtml, 'id="new-channel-name"');
    $quickDescPos = strpos($w74QuickHtml, 'id="new-channel-desc"');
    $quickIdPos = strpos($w74QuickHtml, 'id="new-channel-id"');
    $quickUrlPos = strpos($w74QuickHtml, 'id="new-channel-url"');
    $quickProfilePos = strpos($w74QuickHtml, 'id="new-channel-profile"');
    check(
        $quickNamePos !== false && $quickDescPos !== false && $quickIdPos !== false
            && $quickUrlPos !== false && $quickProfilePos !== false
            && $quickNamePos < $quickDescPos && $quickDescPos < $quickIdPos
            && $quickIdPos < $quickUrlPos && $quickUrlPos < $quickProfilePos
            && str_contains($w74QuickHtml, 'class="field full"><label for="new-channel-desc">')
            && str_contains($w74QuickHtml, '不支持中文和空格'),
        '2026-12-24 quick form order name -> description -> id -> url -> profile with name hint'
    );
    $w74AdvHtml = \Streaming\Http\View::newChannel($w74Ctx + [
        'advanced' => true,
        'prefill' => ['name' => 'abc', 'channel_id' => 'abc1', 'url' => 'rtsp://10.0.0.1/x', 'profile' => 'h264-360', 'description' => '预填描述'],
    ]);
    check(
        str_contains($w74AdvHtml, 'wizard-pane') && str_contains($w74AdvHtml, 'value="abc"')
            && str_contains($w74AdvHtml, 'value="abc1"') && str_contains($w74AdvHtml, 'rtsp://10.0.0.1/x')
            && str_contains($w74AdvHtml, '预填描述') && str_contains($w74AdvHtml, '#description 预填描述')
            && str_contains($w74AdvHtml, '"segment":"10"'),
        'w74 advanced config prefilled from quick 5 fields'
    );
    $advNamePos = strpos($w74AdvHtml, 'id="new-channel-name"');
    $advDescPos = strpos($w74AdvHtml, 'id="wiz-desc"');
    $advIdPos = strpos($w74AdvHtml, 'id="new-channel-id"');
    check(
        $advNamePos !== false && $advDescPos !== false && $advIdPos !== false
            && $advNamePos < $advDescPos && $advDescPos < $advIdPos
            && str_contains($w74AdvHtml, 'class="field full"><label for="wiz-desc">')
            && str_contains($w74AdvHtml, '不支持中文和空格'),
        '2026-12-24 advanced form description follows name and shows name rule'
    );
    $w74ListHtml = \Streaming\Http\View::channels(['channels' => [[
        'name' => 'demo', 'channel_id' => 'demo1', 'type' => 'transcode', 'desired' => 'on', 'observed' => 'RUNNING',
        'enabled' => true, 'digest' => 'd', 'source' => 'rtsp://x', 'outputs' => [], 'quality' => null,
        'description' => '说明', 'recent_update' => ['state' => 'normal', 'age_ms' => 800],
        'cache' => ['bytes' => 2048, 'quota' => 1048576, 'ratio' => 0.002, 'kind' => 'disk'],
        'uptime_seconds' => 120, 'restarts' => 2, 'last_event' => ['kind' => 'task.started', 'at' => time() - 5],
        'bitrate_kbps' => 600,
    ]]], $w74Ctx);
    check(
        str_contains($w74ListHtml, 'data-action="toggle-ui-mode"') && str_contains($w74ListHtml, 'mode-simple')
            && str_contains($w74ListHtml, 'simple-only') && str_contains($w74ListHtml, 'adv-only')
            && str_contains($w74ListHtml, '最近更新') && str_contains($w74ListHtml, '缓存大小')
            && str_contains($w74ListHtml, '0.8 秒前') && str_contains($w74ListHtml, '2.0 KiB / 1.0 MiB')
            && str_contains($w74ListHtml, '600 kbps'),
        'w74 channel list simple/advanced columns'
    );
    $w74DetailData = [
        'name' => 'demo', 'tab' => 'overview',
        'channel' => ['channel_id' => 'demo1', 'type' => 'transcode', 'desired_state' => 'on', 'observed_state' => 'RUNNING'],
        'config' => [
            'exists' => true, 'raw' => "#type transcode\n", 'digest' => 'd',
            'inputs' => [['url' => 'rtsp://10.0.0.1/x']], 'outputs' => [['type' => 'hls', 'profile' => 'h264-360']],
        ],
        'description' => '频道描述',
        'tasks' => [], 'events' => [], 'runs' => [], 'sources' => [], 'outputs' => [], 'logs' => [], 'previews' => [],
        'playlist' => ['available' => false], 'plan' => null, 'plan_error' => '',
        'service_summary' => $w74Summary,
        'update_history' => array_slice($w74Hist3, 0, 10),
    ];
    $w74DetailHtml = \Streaming\Http\View::channelDetail($w74DetailData, $w74Ctx);
    $w74PSlices = strpos($w74DetailHtml, '切片情况');
    $w74PCache = strpos($w74DetailHtml, '缓存大小');
    $w74PUpdate = strpos($w74DetailHtml, '更新情况');
    $w74PHist = strpos($w74DetailHtml, '更新历史记录');
    check(
        $w74PSlices !== false && $w74PCache !== false && $w74PUpdate !== false && $w74PHist !== false
            && $w74PSlices < $w74PCache && $w74PCache < $w74PUpdate && $w74PUpdate < $w74PHist,
        'w74 detail basic view order slices/cache/update/history'
    );
    check(
        str_contains($w74DetailHtml, 'id="svc-basic"') && str_contains($w74DetailHtml, 'svc-slices-entries')
            && str_contains($w74DetailHtml, 'svc-cache-bytes') && str_contains($w74DetailHtml, 'svc-update-state')
            && str_contains($w74DetailHtml, 'svc-history') && str_contains($w74DetailHtml, '高级信息')
            && str_contains($w74DetailHtml, 'tabs adv-only') && str_contains($w74DetailHtml, '频道描述')
            && str_contains($w74DetailHtml, 'rtsp://10.0.0.1/x') && str_contains($w74DetailHtml, 'h264-360'),
        'w74 detail basic view blocks and advanced info entry'
    );
    $detailDescPos = strpos($w74DetailHtml, '<div class="detail-desc">频道描述</div>');
    $detailMetaPos = strpos($w74DetailHtml, '<div class="detail-meta">');
    check(
        $detailDescPos !== false && $detailMetaPos !== false && $detailDescPos < $detailMetaPos
            && !str_contains($w74DetailHtml, '<span>描述 <b>'),
        '2026-12-24 detail shows description under channel name, not in meta row'
    );
    $w74NoDescHtml = \Streaming\Http\View::channelDetail(array_merge($w74DetailData, ['description' => '']), $w74Ctx);
    check(!str_contains($w74NoDescHtml, 'detail-desc'), '2026-12-24 detail omits empty description block');
    check(
        str_contains($w74DetailHtml, 'data-action="svc-history-next"') && str_contains($w74DetailHtml, '查看事件')
            && str_contains($w74DetailHtml, '/channels/demo?tab=events')
            && str_contains($w74DetailHtml, 'class="btn simple-only" href="/channels/demo?tab=config">编辑</a>')
            && str_contains($w74DetailHtml, 'class="btn adv-only" href="/channels/demo/edit">编辑</a>'),
        'w75 detail history links events/next page and mode-aware edit links'
    );
    check(
        !str_contains($w74ListHtml, 'href="/channels/demo?tab=config">编辑</a>')
            && !str_contains($w74ListHtml, 'href="/channels/demo/edit">编辑</a>')
            && str_contains($w74ListHtml, 'href="/channels/demo">详情</a>')
            && str_contains($w74DetailHtml, 'class="btn btn-danger" data-action="config-delete" data-channel="demo"'),
        'w75 list has no edit; edit and delete are on detail'
    );
    // 2026-12-24：列表行操作最多 3 个，重试出现时不显示重启，详情始终可见；简单/高级模式详情头部都有删除。
    $opsBase = [
        'name' => 'opsrow', 'channel_id' => 'ops1', 'type' => 'transcode', 'enabled' => true, 'digest' => 'd',
        'source' => 'rtsp://x', 'outputs' => [], 'quality' => null, 'description' => '',
        'recent_update' => ['state' => 'normal', 'age_ms' => 800],
        'cache' => ['bytes' => 0, 'quota' => 0, 'ratio' => 0, 'kind' => 'disk'],
        'uptime_seconds' => 120, 'restarts' => 0, 'last_event' => null, 'bitrate_kbps' => 600,
    ];
    $opsListHtml = \Streaming\Http\View::channels(['channels' => [
        array_merge($opsBase, ['name' => 'opsrun', 'observed' => 'RUNNING', 'desired' => 'on']),
        array_merge($opsBase, ['name' => 'opsquar', 'observed' => 'QUARANTINED', 'desired' => 'on']),
        array_merge($opsBase, ['name' => 'opsstop', 'observed' => 'STOPPED', 'desired' => 'off']),
        array_merge($opsBase, ['name' => 'opsfail', 'observed' => 'FAILED', 'desired' => 'on']),
    ]], $w74Ctx);
    $opsRow = static function (string $html, string $name): string {
        if (preg_match('#<tr[^>]*>(?:(?!</tr>).)*?href="/channels/' . preg_quote($name, '#') . '".*?</tr>#s', $html, $m) !== 1) {
            return '';
        }
        return $m[0];
    };
    $opsRunRow = $opsRow($opsListHtml, 'opsrun');
    $opsQuarRow = $opsRow($opsListHtml, 'opsquar');
    $opsStopRow = $opsRow($opsListHtml, 'opsstop');
    $opsFailRow = $opsRow($opsListHtml, 'opsfail');
    $opsCount = static function (string $row): int {
        return substr_count($row, 'data-action="') + (str_contains($row, '>详情</a>') ? 1 : 0);
    };
    check(
        $opsRunRow !== '' && $opsCount($opsRunRow) === 3
            && str_contains($opsRunRow, 'data-action="stop"') && str_contains($opsRunRow, 'data-action="restart"')
            && !str_contains($opsRunRow, 'data-action="retry"') && !str_contains($opsRunRow, '编辑')
            && str_contains($opsRunRow, '>详情</a>'),
        '2026-12-24 running row has stop/restart/detail only',
        'row=' . substr($opsRunRow, 0, 600)
    );
    check(
        $opsQuarRow !== '' && $opsCount($opsQuarRow) === 3
            && str_contains($opsQuarRow, 'data-action="stop"') && str_contains($opsQuarRow, 'data-action="retry"')
            && !str_contains($opsQuarRow, 'data-action="restart"') && str_contains($opsQuarRow, '>详情</a>'),
        '2026-12-24 quarantined row uses retry instead of restart',
        'row=' . substr($opsQuarRow, 0, 600)
    );
    check(
        $opsStopRow !== '' && $opsCount($opsStopRow) === 2
            && str_contains($opsStopRow, 'data-action="start"') && str_contains($opsStopRow, '>详情</a>')
            && !str_contains($opsStopRow, 'data-action="stop"') && !str_contains($opsStopRow, 'data-action="restart"')
            && !str_contains($opsStopRow, '编辑'),
        '2026-12-24 stopped row has start/detail only',
        'row=' . substr($opsStopRow, 0, 600)
    );
    check(
        $opsFailRow !== '' && $opsCount($opsFailRow) === 3
            && str_contains($opsFailRow, 'data-action="stop"') && str_contains($opsFailRow, 'data-action="restart"')
            && str_contains($opsFailRow, '>详情</a>'),
        '2026-12-24 failed row still shows stop/restart/detail',
        'row=' . substr($opsFailRow, 0, 600)
    );
    check(
        str_contains($w74DetailHtml, 'data-action="stop"') && str_contains($w74DetailHtml, 'data-action="restart"')
            && str_contains($w74DetailHtml, 'class="btn simple-only" href="/channels/demo?tab=config">编辑</a>')
            && str_contains($w74DetailHtml, 'class="btn adv-only" href="/channels/demo/edit">编辑</a>'),
        '2026-12-24 detail keeps edit entry and action buttons'
    );
    $t2026AppJs = (string)@file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($t2026AppJs, 'openDeleteChannelDialog')
            && str_contains($t2026AppJs, 'data-delete-confirm')
            && str_contains($t2026AppJs, '正在删除…')
            && str_contains($t2026AppJs, '当前无运行实例')
            && str_contains($t2026AppJs, '频道已删除并归档')
            && !str_contains($t2026AppJs, '确定删除频道 ')
            && str_contains($t2026AppJs, 'openDeleteChannelDialog(target)'),
        '2026-12-24 delete uses in-page confirmation dialog'
    );
    check(
        str_contains($t2026AppJs, 'config.delete_partial')
            && str_contains($t2026AppJs, '配置已归档')
            && str_contains($t2026AppJs, '请求结果未知')
            && str_contains($t2026AppJs, 'config.not_found'),
        '2026-12-24 delete dialog distinguishes archived-with-cleanup-failure from retryable failure'
    );
    $w74EmptyDetail = \Streaming\Http\View::channelDetail(
        array_merge($w74DetailData, ['service_summary' => null, 'update_history' => []]),
        $w74Ctx
    );
    check(
        str_contains($w74EmptyDetail, '尚未生成切片') && str_contains($w74EmptyDetail, '暂无缓存')
            && str_contains($w74EmptyDetail, '暂无更新记录'),
        'w74 detail basic view empty states without fake data'
    );
    $w74CfgHtml = \Streaming\Http\View::channelDetail(array_merge($w74DetailData, ['tab' => 'config']), $w74Ctx);
    check(
        str_contains($w74CfgHtml, 'basic-edit-form') && str_contains($w74CfgHtml, 'id="basic-input-url"')
            && str_contains($w74CfgHtml, 'id="basic-profile"') && str_contains($w74CfgHtml, 'id="basic-desc"')
            && str_contains($w74CfgHtml, 'basic-save') && str_contains($w74CfgHtml, '高级配置'),
        'w74 config tab has quick basic edit'
    );
    $cfgNamePos = strpos($w74CfgHtml, 'id="basic-name"');
    $cfgDescPos = strpos($w74CfgHtml, 'id="basic-desc"');
    $cfgIdPos = strpos($w74CfgHtml, 'id="basic-channel-id"');
    $cfgUrlPos = strpos($w74CfgHtml, 'id="basic-input-url"');
    $cfgProfilePos = strpos($w74CfgHtml, 'id="basic-profile"');
    check(
        $cfgNamePos !== false && $cfgDescPos !== false && $cfgIdPos !== false
            && $cfgUrlPos !== false && $cfgProfilePos !== false
            && $cfgNamePos < $cfgDescPos && $cfgDescPos < $cfgIdPos
            && $cfgIdPos < $cfgUrlPos && $cfgUrlPos < $cfgProfilePos
            && str_contains($w74CfgHtml, 'class="field full"><label for="basic-desc">'),
        '2026-12-24 quick edit order name -> description -> id -> url -> profile'
    );
    $w74AppJs2 = (string)@file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($w74AppJs2, 'toggle-ui-mode') && str_contains($w74AppJs2, 'quick-create-form')
            && str_contains($w74AppJs2, 'basic-edit-form') && str_contains($w74AppJs2, 'service-summary')
            && str_contains($w74AppJs2, 'update-history') && str_contains($w74AppJs2, 'tva_ui_mode'),
        'w74 app.js wires mode toggle, quick create, basic edit and service refresh'
    );
    check(
        str_contains($w74AppJs2, 'channelNameError') && str_contains($w74AppJs2, 'CHANNEL_NAME_RE')
            && str_contains($w74AppJs2, 'setFieldError') && str_contains($w74AppJs2, '不支持中文和空格')
            && str_contains($w74AppJs2, 'segment: "10"') && str_contains($w74AppJs2, 'row.segment || "10"'),
        '2026-12-24 app.js validates channel name and defaults segment to 10'
    );
    check(
        str_contains($w74AppJs2, 'svc-history-next') && str_contains($w74AppJs2, '/edit">进入高级配置</a>')
            && str_contains($w74AppJs2, '?tab=events')
            && str_contains($w74AppJs2, 'offset=') && str_contains($w74AppJs2, 'svcHistoryOffset'),
        'w75 app.js paginates history, links events and advanced config'
    );

    // 预检 fatal 阻断（协议不可用）：引擎预检失败时抛出 PreflightException（快速创建据此不落盘）。
    $w74Caps = new \Streaming\Kernel\CapabilityIndex(
        encoders: ['libx264' => true, 'aac' => true],
        filters: ['scale' => true],
        protocols: ['file' => true, 'lavfi' => true],
        muxers: ['hls' => true],
        demuxers: ['lavfi' => true],
        version: 'test',
        available: true,
    );
    $w74PreCtx = new RuntimeContext(
        root: $root,
        paths: ['config' => $root . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist'],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: $w74Caps,
    );
    $w74PreEngine = new \Streaming\Kernel\ReconcileEngine(
        store: StateStore::open($tmp . '/w74pre.sqlite'),
        loader: new ConfigLoader(),
        planner: $planner,
        preflight: new PreflightRunner(),
        supervisor: $supervisor,
        context: $w74PreCtx,
        tvlistDir: $tmp . '/w74pre-tvlist',
        skipPreflight: false,
    );
    $w74PreThrown = false;
    try {
        $w74PreEngine->planRaw('w74pre', "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/live/p\n#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w74pre-out\n", true);
    } catch (\Streaming\Kernel\PreflightException $e) {
        $w74PreThrown = true;
    } catch (\Throwable $e) {
        $w74PreThrown = false;
    }
    check($w74PreThrown, 'w74 preflight fatal blocks quick-create style plan');

    // W55（0.6.1）：multi-pass 稳定性 —— pass1 必须与 pass2 用同一套输出流，
    // 否则音频/视频起始时间不同（TS/RTMP 采集常见）时两遍 CFR 帧数会差 1-2 帧，
    // x264 在末帧读 mbtree 统计越界（Incomplete MB-tree stats file，退出码 187）。
    $w55MpBase = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#inputs.0.test.audio sine\n#encode.multiPass on\n"
        . "#outputs.0.name file\n#outputs.0.type file\n#outputs.0.profile h264-360\n"
        . "#outputs.0.path {$tmp}/w55-out.mp4\n";
    $w55MpPlan = $planner->plan($loader->loadString($w55MpBase, 'w55mp'), $context);
    $w55Pass1 = null;
    $w55Pass2 = null;
    foreach ($w55MpPlan->processes as $w55P) {
        if ($w55P->role === 'pass1') {
            $w55Pass1 = $w55P;
        }
        if ($w55P->role === 'main') {
            $w55Pass2 = $w55P;
        }
    }
    check($w55Pass1 !== null && $w55Pass2 !== null, 'w55 multi-pass has two passes');
    if ($w55Pass1 !== null && $w55Pass2 !== null) {
        check(
            !in_array('-an', $w55Pass1->argv, true),
            'w55 pass1 keeps audio stream (no -an)',
            implode(' ', $w55Pass1->argv)
        );
        check(
            in_array('-c:a', $w55Pass1->argv, true) && in_array('-c:a', $w55Pass2->argv, true),
            'w55 both passes encode audio'
        );
        $w55Maps = static function (array $argv): array {
            $maps = [];
            foreach ($argv as $i => $v) {
                if ($v === '-map') {
                    $maps[] = (string)($argv[$i + 1] ?? '');
                }
            }
            return $maps;
        };
        check($w55Maps($w55Pass1->argv) === $w55Maps($w55Pass2->argv), 'w55 both passes map the same streams');
        check(
            in_array('-pass', $w55Pass1->argv, true) && in_array('null', $w55Pass1->argv, true),
            'w55 pass1 still writes null output'
        );
    }
    // 默认（multiPass off）仍然只有一个 main 进程、argv 不含 -pass。
    $w55NoMp = $planner->plan(
        $loader->loadString(str_replace("#encode.multiPass on\n", '', $w55MpBase), 'w55mp2'),
        $context
    );
    check(
        count($w55NoMp->processes) === 1 && !in_array('-pass', $w55NoMp->processes[0]->argv, true),
        'w55 multi-pass off keeps single process'
    );

    // W55：雪碧图周期刷新（sprite.refresh，默认 off）。
    $w55SpriteBase = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#outputs.0.type hls\n#outputs.0.profile h264-360\n#outputs.0.path {$tmp}/w55-sprite\n"
        . "#preview.enabled true\n#thumbnail.enabled true\n#sprite.enabled true\n";
    $w55SpriteDef = null;
    foreach ($planner->plan($loader->loadString($w55SpriteBase, 'w55sp'), $context)->processes as $w55P) {
        if ($w55P->role === 'sprite') {
            $w55SpriteDef = $w55P;
        }
    }
    check(
        $w55SpriteDef !== null && !isset($w55SpriteDef->labels['batchRefresh']),
        'w55 sprite refresh off by default'
    );
    $w55SpriteOn = null;
    foreach ($planner->plan($loader->loadString($w55SpriteBase . "#sprite.refresh 60s\n", 'w55sp2'), $context)->processes as $w55P) {
        if ($w55P->role === 'sprite') {
            $w55SpriteOn = $w55P;
        }
    }
    check(
        ($w55SpriteOn?->labels['batchRefresh'] ?? '') === '60',
        'w55 sprite refresh label carries seconds',
        (string)($w55SpriteOn?->labels['batchRefresh'] ?? '')
    );
    $w55SchemaFields = array_column(
        \Streaming\Plugin\Transcode\Schema::build()->validate(['type' => 'transcode', 'sprite' => ['refresh' => 'soon']]),
        'field'
    );
    check(in_array('sprite.refresh', $w55SchemaFields, true), 'w55 invalid sprite refresh rejected');

    if (DIRECTORY_SEPARATOR === '/') {
        // 周期刷新：成功后写下次时间；未到点不重跑；到点重置为 IDLE 再跑一次，且不堆积。
        $w55Store = StateStore::open($tmp . '/w55-refresh.sqlite');
        $w55Sup = new Supervisor($w55Store, new ProcessBackend($tmp . '/w55-logs', $tmp . '/w55-media'));
        $w55Store->upsertChannel('sr', 'transcode', 'd', true);
        $w55Cfg = new ChannelConfig('sr', 'transcode', '', '', [], 'digest');
        $w55MainSpec = new ProcessSpec(role: 'main', binary: '/bin/sh', argv: ['/bin/sh', '-c', 'sleep 30'], labels: ['restartInterval' => 'off']);
        $w55SpriteSpec = new ProcessSpec(
            role: 'sprite',
            binary: '/bin/sh',
            argv: ['/bin/sh', '-c', 'exit 0'],
            dependsOn: ['main'],
            labels: ['batch' => '1', 'batchRefresh' => '60', 'outputKind' => '']
        );
        $w55RefreshPlan = new TaskPlan('service', [$w55MainSpec, $w55SpriteSpec]);
        $w55Budget = 3;
        $w55Sup->reconcileChannel($w55Store->getChannel('sr'), $w55Cfg, $w55RefreshPlan, $w55Budget);
        usleep(600000);
        $w55Budget = 3;
        $w55Sup->reconcileChannel($w55Store->getChannel('sr'), $w55Cfg, $w55RefreshPlan, $w55Budget);
        $w55Task = $w55Store->getTask('sr:sprite');
        check(($w55Task['state'] ?? '') === 'EXITED_OK', 'w55 sprite batch exits ok', (string)($w55Task['state'] ?? '?'));
        check(
            (int)($w55Task['next_restart_at'] ?? 0) > time() - 5,
            'w55 sprite schedules next refresh',
            'next=' . (string)($w55Task['next_restart_at'] ?? 0)
        );
        $w55Budget = 3;
        $w55Sup->reconcileChannel($w55Store->getChannel('sr'), $w55Cfg, $w55RefreshPlan, $w55Budget);
        check(
            (string)($w55Store->getTask('sr:sprite')['state'] ?? '') === 'EXITED_OK',
            'w55 sprite not refreshed before due'
        );
        $w55Store->updateTask('sr:sprite', ['next_restart_at' => time() - 1]);
        $w55Budget = 3;
        $w55Sup->reconcileChannel($w55Store->getChannel('sr'), $w55Cfg, $w55RefreshPlan, $w55Budget);
        $w55Task = $w55Store->getTask('sr:sprite');
        check(
            in_array((string)($w55Task['state'] ?? ''), ['RUNNING', 'EXITED_OK'], true),
            'w55 sprite refreshes when due',
            (string)($w55Task['state'] ?? '?')
        );
        check(
            count(array_filter(
                $w55Store->listTasks('sr'),
                static fn (array $t): bool => (string)($t['role'] ?? '') === 'sprite'
            )) === 1,
            'w55 sprite refresh does not stack'
        );
        check(
            in_array('task.batch.refresh', array_column($w55Store->listEvents('sr', 50), 'kind'), true),
            'w55 sprite refresh event recorded'
        );
        $w55Sup->stopChannel('sr');

        // 按需空闲：清掉入口播放列表与切片，保留 preview/；普通停止（desired off）不清空。
        $w55Dir = $tmp . '/w55-idle/publish';
        @mkdir($w55Dir . '/preview', 0700, true);
        file_put_contents($w55Dir . '/playlist.m3u8', "#EXTM3U\n");
        file_put_contents($w55Dir . '/master.m3u8', "#EXTM3U\n");
        file_put_contents($w55Dir . '/000001.ts', 'x');
        file_put_contents($w55Dir . '/000002.ts', 'x');
        file_put_contents($w55Dir . '/preview/000001.jpg', 'jpg');
        $w55PurgeStore = StateStore::open($tmp . '/w55-purge.sqlite');
        $w55PurgeSup = new Supervisor($w55PurgeStore, new ProcessBackend($tmp . '/w55-plogs', $tmp . '/w55-pmedia'));
        $w55PurgeStore->upsertChannel('pd', 'transcode', 'd', true);
        $w55PurgeStore->upsertTask('pd:main', 'pd', 'main', 'on', 'h');
        $w55PurgeStore->updateTask('pd:main', ['state' => 'IDLE', 'output_kind' => 'hls', 'output_target' => $w55Dir]);
        $w55PurgeSup->idleChannel('pd');
        check(
            !is_file($w55Dir . '/playlist.m3u8') && !is_file($w55Dir . '/master.m3u8')
                && !is_file($w55Dir . '/000001.ts') && !is_file($w55Dir . '/000002.ts'),
            'w55 idle purges stale playlist and segments'
        );
        check(is_file($w55Dir . '/preview/000001.jpg'), 'w55 idle keeps preview artifacts');
        file_put_contents($w55Dir . '/playlist.m3u8', "#EXTM3U\n");
        $w55PurgeSup->stopChannel('pd');
        check(is_file($w55Dir . '/playlist.m3u8'), 'w55 plain stop does not purge output');
    }

    // ===== 2026-12-25：频道默认自动发布 / 只处理不发布 / 失败重试 / 发布路径探测 =====
    $autoBase = $tmp . '/auto-publish';
    foreach (['config', 'tvlist', 'media/root'] as $autoDir) {
        @mkdir($autoBase . '/' . $autoDir, 0700, true);
    }
    $autoConfig = $controlConfig;
    $autoConfig['paths']['config'] = $autoBase . '/config';
    $autoConfig['paths']['tvlist'] = $autoBase . '/tvlist';
    $autoConfig['paths']['media'] = $autoBase . '/media';
    $autoConfig['paths']['logs'] = $autoBase . '/logs';
    $autoConfig['storage'] = [
        'tmpfs' => ['serviceRoot' => 'svc-auto', 'preferMount' => ''],
        'memorySweepSeconds' => 15,
        'memoryHotInterval' => 1,
    ];
    $autoRoot = $autoBase . '/media/root';
    $autoRegistry = new \Streaming\Kernel\PublishRegistry($autoBase . '/config/publish.json');
    $autoRegistry->saveSettings(['defaultPath' => '/', 'root' => $autoRoot, 'aliases' => [], 'port' => 0]);
    $autoContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: [
            'root' => $root,
            'config' => $autoBase . '/config',
            'encoding_params' => $root . '/config/encoding-params',
            'tvlist' => $autoBase . '/tvlist',
            'media' => $autoBase . '/media',
            'logs' => $autoBase . '/logs',
        ],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        storage: $autoConfig['storage'],
    );
    $autoSup = new \Streaming\Kernel\Supervisor($store, $backend);
    $autoEngine = new \Streaming\Kernel\ReconcileEngine(
        store: $store,
        loader: new \Streaming\Kernel\ConfigLoader(),
        planner: $planner,
        preflight: new \Streaming\Kernel\PreflightRunner(),
        supervisor: $autoSup,
        context: $autoContext,
        tvlistDir: $autoBase . '/tvlist',
        skipPreflight: true,
    );
    $autoSyncCalls = [];
    $autoSyncFail = false;
    $autoSync = static function (array $entries, bool $selfTest) use (&$autoSyncCalls, &$autoSyncFail): array {
        $autoSyncCalls[] = $entries;
        if ($autoSyncFail) {
            throw new \RuntimeException('forced publish failure');
        }
        return [
            'applied' => true, 'mode' => 'access_filter', 'groups' => count($entries),
            'site' => '/tmp/fake-auto.caddy', 'rules' => [], 'backup' => '',
        ];
    };
    $autoServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19995', $store, $autoEngine, $autoSup, $autoContext, $autoConfig, $autoSync, null
    );
    $autoRaw = "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/live/auto\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
        . "#outputs.0.pathMode follow\n#outputs.0.storage.mode disk\n#storage.maxBytes 1048576\n";
    $autoSave = $autoServer->handle([
        'request_id' => 'auto-pub-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autopub', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $autoChannelId = (string)($autoSave['data']['channel_id'] ?? '');
    $autoEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autopub' && !empty($candidateEntry['auto_publish'])) {
            $autoEntry = $candidateEntry;
            break;
        }
    }
    $autoMapping = $autoRegistry->mappingState();
    check(
        ($autoSave['ok'] ?? false) === true
            && ($autoSave['data']['publish']['attempted'] ?? false) === true
            && ($autoSave['data']['publish']['ok'] ?? false) === true
            && ($autoSave['data']['publish']['url'] ?? '') === '/' . $autoChannelId . '/playlist.m3u8'
            && is_array($autoEntry) && ($autoEntry['path'] ?? '') === '/' . $autoChannelId
            && ($autoEntry['auto_publish'] ?? false) === true
            && ($autoMapping['applied'] ?? false) === true
            && $autoSyncCalls !== [],
        '2026-12-25 new channel auto creates publish entry and applies mapping',
        json_encode(['publish' => $autoSave['data']['publish'] ?? null, 'entry' => $autoEntry, 'mapping' => $autoMapping], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 只处理不发布：不创建入口、不应用映射，状态从策略字段返回。
    $autoNoneRaw = $autoRaw . "#publish.policy none\n";
    $autoCallsBeforeNone = count($autoSyncCalls);
    $autoNoneSave = $autoServer->handle([
        'request_id' => 'auto-none-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autonone', 'raw' => $autoNoneRaw, 'if_digest' => ''],
    ]);
    $autoNoneEntries = array_values(array_filter(
        $autoRegistry->all(),
        static fn (array $e): bool => ($e['channel'] ?? '') === 'autonone'
    ));
    $autoKernel = new \Streaming\Http\HttpKernel(
        $autoConfig, $store, $autoEngine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19994'), $autoContext, null, null
    );
    $autoMapMethod = new ReflectionMethod($autoKernel, 'publishMappingData');
    $autoStateMethod = new ReflectionMethod($autoKernel, 'publishStateFor');
    $autoMapNone = (array)$autoMapMethod->invoke($autoKernel);
    $stateNone = (array)$autoStateMethod->invoke(
        $autoKernel, 'autonone', $autoMapNone['exposure']['autonone'] ?? null, 'none'
    );
    $autoMapPub = (array)$autoMapMethod->invoke($autoKernel);
    $statePub = (array)$autoStateMethod->invoke(
        $autoKernel, 'autopub', $autoMapPub['exposure']['autopub'] ?? null, 'auto'
    );
    check(
        ($autoNoneSave['ok'] ?? false) === true
            && ($autoNoneSave['data']['publish']['attempted'] ?? true) === false
            && ($autoNoneSave['data']['publish']['policy'] ?? '') === 'none'
            && ($autoNoneSave['data']['publish']['state'] ?? '') === 'process_only'
            && $autoNoneEntries === [] && count($autoSyncCalls) === $autoCallsBeforeNone
            && ($stateNone['policy'] ?? '') === 'none' && ($stateNone['state'] ?? '') === 'process_only'
            && ($stateNone['label'] ?? '') === '未发布（只处理，不发布）' && ($stateNone['published'] ?? true) === false,
        '2026-12-25 process-only policy skips publish and reports state',
        json_encode(['save' => $autoNoneSave['data']['publish'] ?? null, 'entries' => count($autoNoneEntries), 'state' => $stateNone], JSON_UNESCAPED_UNICODE)
    );
    check(
        ($stateNone['policy'] ?? '') === 'none' && ($stateNone['state'] ?? '') === 'process_only'
            && ($stateNone['status'] ?? '') === 'unpublished'
            && ($stateNone['label'] ?? '') === '未发布（只处理，不发布）' && ($stateNone['published'] ?? true) === false,
        '2026-12-25 process-only state exposes policy/status/reason fields',
        json_encode(array_intersect_key($stateNone, array_flip(['policy', 'status', 'label', 'reason', 'entryId', 'hint'])), JSON_UNESCAPED_UNICODE)
    );
    $autoCallsBeforeMap = count($autoSyncCalls);
    $autoApplyResp = $autoServer->handle([
        'request_id' => 'auto-apply-mapping-skip-none', 'actor' => 'test', 'action' => 'publish.apply_mapping',
        'payload' => [],
    ]);
    $autoLastSync = $autoSyncCalls[count($autoSyncCalls) - 1] ?? [];
    $autoNoneMapped = false;
    foreach ((array)$autoLastSync as $syncEntry) {
        if (is_array($syncEntry) && ($syncEntry['channel'] ?? '') === 'autonone') {
            $autoNoneMapped = true;
            break;
        }
    }
    check(
        ($autoApplyResp['ok'] ?? false) === true && count($autoSyncCalls) > $autoCallsBeforeMap && !$autoNoneMapped,
        '2026-12-25 global mapping apply excludes process-only channels',
        json_encode(['noneMapped' => $autoNoneMapped, 'entries' => count((array)$autoLastSync)], JSON_UNESCAPED_UNICODE)
    );
    check(
        ($statePub['state'] ?? '') === 'published' && ($statePub['status'] ?? '') === 'published'
            && ($statePub['published'] ?? false) === true
            && ($statePub['label'] ?? '') === '已发布'
            && ($statePub['url'] ?? '') === '/' . $autoChannelId . '/playlist.m3u8',
        '2026-12-25 auto-published channel state is published',
        json_encode($statePub, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 高级模式将策略从只处理改为自动发布后，保存即自动发布。
    $autoNoneToAuto = $autoServer->handle([
        'request_id' => 'auto-none-to-auto', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autonone', 'raw' => $autoRaw, 'if_digest' => (string)($autoNoneSave['data']['digest'] ?? '')],
    ]);
    $autoNoneAutoEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autonone' && !empty($candidateEntry['auto_publish'])) {
            $autoNoneAutoEntry = $candidateEntry;
            break;
        }
    }
    check(
        ($autoNoneToAuto['ok'] ?? false) === true
            && ($autoNoneToAuto['data']['publish']['ok'] ?? false) === true
            && is_array($autoNoneAutoEntry)
            && count($autoSyncCalls) > $autoCallsBeforeNone,
        '2026-12-25 changing policy from process-only to auto publishes on save',
        json_encode($autoNoneToAuto['data']['publish'] ?? $autoNoneToAuto['code'] ?? null, JSON_UNESCAPED_UNICODE)
    );
    // 切回“只处理，不发布”：移除自动入口并重新应用映射。
    $autoCallsBeforeBackNone = count($autoSyncCalls);
    $autoBackNone = $autoServer->handle([
        'request_id' => 'auto-auto-to-none', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autonone', 'raw' => $autoNoneRaw, 'if_digest' => (string)($autoNoneToAuto['data']['digest'] ?? '')],
    ]);
    $autoBackEntries = array_values(array_filter(
        $autoRegistry->all(),
        static fn (array $e): bool => ($e['channel'] ?? '') === 'autonone'
    ));
    $autoBackLastSync = $autoSyncCalls[count($autoSyncCalls) - 1] ?? [];
    $autoBackMapped = false;
    foreach ((array)$autoBackLastSync as $syncEntry) {
        if (is_array($syncEntry) && ($syncEntry['channel'] ?? '') === 'autonone') {
            $autoBackMapped = true;
            break;
        }
    }
    check(
        ($autoBackNone['ok'] ?? false) === true
            && ($autoBackNone['data']['publish']['ok'] ?? false) === true
            && ($autoBackNone['data']['publish']['policy'] ?? '') === 'none'
            && ($autoBackNone['data']['publish']['status'] ?? '') === 'unpublished'
            && (int)($autoBackNone['data']['publish']['removed'] ?? 0) >= 1
            && $autoBackEntries === [] && count($autoSyncCalls) > $autoCallsBeforeBackNone && !$autoBackMapped,
        '2026-12-25 switching auto to process-only removes auto entry and applies mapping',
        json_encode(['publish' => $autoBackNone['data']['publish'] ?? null, 'left' => count($autoBackEntries), 'mapped' => $autoBackMapped], JSON_UNESCAPED_UNICODE)
    );
    // 编辑发布路径（输出目录变化）触发自动重新发布，入口 target 跟随更新。
    $autoMovedTarget = $autoRoot . '/' . $autoChannelId . '-moved';
    $autoMovedRaw = "#type transcode\n#enabled false\n#inputs.0.url rtsp://127.0.0.1/live/auto\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
        . "#outputs.0.pathMode custom\n#outputs.0.path {$autoMovedTarget}\n#outputs.0.storage.mode disk\n#storage.maxBytes 1048576\n";
    $autoCallsBeforeMoved = count($autoSyncCalls);
    $autoMovedSave = $autoServer->handle([
        'request_id' => 'auto-moved-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autopub', 'raw' => $autoMovedRaw, 'if_digest' => (string)($autoSave['data']['digest'] ?? '')],
    ]);
    $autoMovedEntry = $autoRegistry->find((string)($autoEntry['id'] ?? ''));
    check(
        ($autoMovedSave['ok'] ?? false) === true
            && ($autoMovedSave['data']['publish']['ok'] ?? false) === true
            && is_array($autoMovedEntry) && ($autoMovedEntry['target'] ?? '') === $autoMovedTarget
            && count($autoSyncCalls) > $autoCallsBeforeMoved,
        '2026-12-25 output path edit re-applies auto publish with new target',
        json_encode(['publish' => $autoMovedSave['data']['publish'] ?? null, 'entry' => $autoMovedEntry], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 删除频道自动移除发布入口并重新应用。
    $autoDelSave = $autoServer->handle([
        'request_id' => 'auto-del-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autodel', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $autoDelEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autodel' && !empty($candidateEntry['auto_publish'])) {
            $autoDelEntry = $candidateEntry;
            break;
        }
    }
    $autoCallsBeforeDel = count($autoSyncCalls);
    $autoDelResp = $autoServer->handle([
        'request_id' => 'auto-del-delete', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => 'autodel'],
    ]);
    $autoDelLeft = array_values(array_filter(
        $autoRegistry->all(),
        static fn (array $e): bool => ($e['channel'] ?? '') === 'autodel'
    ));
    $autoDelLastSync = $autoSyncCalls[count($autoSyncCalls) - 1] ?? [];
    $autoDelMapped = false;
    foreach ((array)$autoDelLastSync as $syncEntry) {
        if (is_array($syncEntry) && ($syncEntry['channel'] ?? '') === 'autodel') {
            $autoDelMapped = true;
            break;
        }
    }
    check(
        ($autoDelSave['ok'] ?? false) === true && is_array($autoDelEntry)
            && ($autoDelResp['ok'] ?? false) === true
            && (int)($autoDelResp['data']['publish']['removed'] ?? 0) >= 1
            && !is_file($autoBase . '/tvlist/autodel.tvlist')
            && $autoDelLeft === [] && count($autoSyncCalls) > $autoCallsBeforeDel && !$autoDelMapped,
        '2026-12-25 deleting channel removes publish entry and re-applies mapping',
        json_encode(['delete' => $autoDelResp['data']['publish'] ?? null, 'left' => count($autoDelLeft), 'mapped' => $autoDelMapped], JSON_UNESCAPED_UNICODE)
    );
    // 自动发布失败：频道仍保存、清理半写入口、记录失败事件；修复后 publish.channel 重试成功。
    $autoSyncFail = true;
    $autoFailSave = $autoServer->handle([
        'request_id' => 'auto-fail-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autofail', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $autoFailEntries = array_values(array_filter(
        $autoRegistry->all(),
        static fn (array $e): bool => ($e['channel'] ?? '') === 'autofail'
    ));
    $autoFailMap = (array)$autoMapMethod->invoke($autoKernel);
    $autoFailState = (array)$autoStateMethod->invoke(
        $autoKernel, 'autofail', $autoFailMap['exposure']['autofail'] ?? null, 'auto'
    );
    $autoFailEvents = array_column($store->listEvents('autofail', 20), 'kind');
    check(
        ($autoFailSave['ok'] ?? false) === true
            && is_file($autoBase . '/tvlist/autofail.tvlist')
            && ($autoFailSave['data']['publish']['attempted'] ?? false) === true
            && ($autoFailSave['data']['publish']['ok'] ?? true) === false
            && ($autoFailSave['data']['publish']['retryable'] ?? false) === true
            && $autoFailEntries === []
            && ($autoFailState['state'] ?? '') === 'failed' && ($autoFailState['label'] ?? '') === '未发布 · 发布失败'
            && str_contains((string)($autoFailState['error'] ?? ''), 'forced publish failure')
            && in_array('publish.auto_failed', $autoFailEvents, true),
        '2026-12-25 auto publish failure keeps channel and reports failure',
        json_encode(['publish' => $autoFailSave['data']['publish'] ?? null, 'state' => $autoFailState, 'events' => $autoFailEvents], JSON_UNESCAPED_UNICODE)
    );
    $autoSyncFail = false;
    $autoRetry = $autoServer->handle([
        'request_id' => 'auto-fail-retry', 'actor' => 'test', 'action' => 'publish.channel',
        'payload' => ['channel' => 'autofail'],
    ]);
    $autoRetryEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autofail' && !empty($candidateEntry['auto_publish'])) {
            $autoRetryEntry = $candidateEntry;
            break;
        }
    }
    check(
        ($autoRetry['ok'] ?? false) === true
            && ($autoRetry['data']['ok'] ?? false) === true
            && is_array($autoRetryEntry)
            && in_array('publish.auto_published', array_column($store->listEvents('autofail', 20), 'kind'), true),
        '2026-12-25 publish.channel retry succeeds after failure',
        json_encode($autoRetry['data'] ?? $autoRetry['code'] ?? null, JSON_UNESCAPED_UNICODE)
    );
    // policy=none 同步清理抛错（仅事件路径）：必须落盘失败状态，刷新后仍可见原因/可重试。
    $autoNoneFailRaw = $autoRaw . "#publish.policy none\n";
    $autoNoneFailSave = $autoServer->handle([
        'request_id' => 'auto-nonefail-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autononefail', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $autoNoneFailEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autononefail' && !empty($candidateEntry['auto_publish'])) {
            $autoNoneFailEntry = $candidateEntry;
        }
    }
    $autoSyncFail = true;
    $autoNoneFailGenBefore = $autoRegistry->generation();
    $autoNoneFailSwitch = $autoServer->handle([
        'request_id' => 'auto-nonefail-switch', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autononefail', 'raw' => $autoNoneFailRaw, 'if_digest' => (string)($autoNoneFailSave['data']['digest'] ?? '')],
    ]);
    $autoSyncFail = false;
    $autoNoneFailGenAfter = $autoRegistry->generation();
    $autoNoneFailMapping = $autoRegistry->mappingState();
    $autoNoneFailEntryAfter = $autoRegistry->find((string)($autoNoneFailEntry['id'] ?? ''));
    $autoNoneFailState = (array)$autoStateMethod->invoke(
        $autoKernel, 'autononefail', ['urls' => ['/autononefail/playlist.m3u8']], 'none'
    );
    check(
        ($autoNoneFailSave['ok'] ?? false) === true
            && ($autoNoneFailSwitch['ok'] ?? false) === true
            && ($autoNoneFailSwitch['data']['publish']['ok'] ?? true) === false
            && str_contains((string)($autoNoneFailMapping['error'] ?? ''), 'forced publish failure')
            && ($autoNoneFailMapping['pending'] ?? true) === false
            && is_array($autoNoneFailEntryAfter)
            && ($autoNoneFailEntryAfter['apply_state'] ?? '') === 'failed'
            && ($autoNoneFailState['status'] ?? '') === 'error'
            && ($autoNoneFailState['state'] ?? '') === 'failed'
            && str_contains((string)($autoNoneFailState['reason'] ?? ''), 'forced publish failure')
            && ($autoNoneFailState['retryable'] ?? false) === true
            && $autoNoneFailGenAfter === $autoNoneFailGenBefore,
        '2026-12-25 sync cleanup failure for process-only persists error state and does not bump generation',
        json_encode([
            'publish' => $autoNoneFailSwitch['data']['publish'] ?? $autoNoneFailSwitch['code'] ?? null,
            'mapping' => $autoNoneFailMapping, 'entry' => $autoNoneFailEntryAfter, 'state' => $autoNoneFailState,
            'gen' => [$autoNoneFailGenBefore, $autoNoneFailGenAfter],
        ], JSON_UNESCAPED_UNICODE)
    );
    $autoNoneFailRetry = $autoServer->handle([
        'request_id' => 'auto-nonefail-retry', 'actor' => 'test', 'action' => 'publish.channel',
        'payload' => ['channel' => 'autononefail'],
    ]);
    $autoNoneFailFinalState = (array)$autoStateMethod->invoke(
        $autoKernel, 'autononefail', ['urls' => []], 'none'
    );
    $autoNoneFailEntryGone = true;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autononefail' && !empty($candidateEntry['auto_publish'])) {
            $autoNoneFailEntryGone = false;
        }
    }
    check(
        ($autoNoneFailRetry['ok'] ?? false) === true
            && ($autoNoneFailRetry['data']['ok'] ?? false) === true
            && ($autoNoneFailRetry['data']['policy'] ?? '') === 'none'
            && $autoNoneFailEntryGone
            && ($autoRegistry->mappingState()['error'] ?? 'x') === ''
            && ($autoNoneFailFinalState['state'] ?? '') === 'process_only',
        '2026-12-25 process-only retry cleans auto entry and clears failure state',
        json_encode(['retry' => $autoNoneFailRetry['data'] ?? $autoNoneFailRetry['code'] ?? null, 'state' => $autoNoneFailFinalState], JSON_UNESCAPED_UNICODE)
    );
    // 列表/详情发布状态与重试/高级配置提示；向导发布策略控件；JS 入口。
    $autoListRow = [
        'name' => 'autopub', 'channel_id' => $autoChannelId, 'type' => 'transcode',
        'desired' => 'off', 'observed' => 'STOPPED', 'enabled' => true, 'digest' => 'd',
        'source' => 'rtsp://127.0.0.1/live/auto', 'outputs' => [], 'quality' => null, 'description' => '',
        'recent_update' => ['state' => 'normal', 'age_ms' => 0],
        'cache' => ['bytes' => 0, 'quota' => 0, 'ratio' => 0, 'kind' => 'disk'],
        'uptime_seconds' => null, 'restarts' => 0, 'last_event' => null, 'bitrate_kbps' => null,
        'publish' => $statePub,
    ];
    $autoListHtml = \Streaming\Http\View::channels(['channels' => [$autoListRow, array_merge($autoListRow, ['name' => 'autonone', 'publish' => $stateNone])]], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    $autoNoneListHtml = \Streaming\Http\View::channels(['channels' => [array_merge($autoListRow, ['name' => 'autonone', 'publish' => $stateNone])]], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    $autoFailDetailHtml = \Streaming\Http\View::channelDetail(array_merge($w74DetailData, [
        'name' => 'autofail',
        'publish_state' => $autoFailState,
        'publishExposure' => ['urls' => ['/autofail-id/playlist.m3u8'], 'custom' => false],
    ]), $w74Ctx);
    $autoNoneDetailHtml = \Streaming\Http\View::channelDetail(array_merge($w74DetailData, [
        'name' => 'autonone',
        'publish_state' => $stateNone,
        'publishExposure' => ['urls' => ['/autonone-id/playlist.m3u8'], 'custom' => false],
    ]), $w74Ctx);
    $autoJs = (string)@file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($autoListHtml, '已发布') && str_contains($autoNoneListHtml, '只处理，不发布')
            && str_contains($autoFailDetailHtml, '发布失败') && str_contains($autoFailDetailHtml, '重试发布')
            && str_contains($autoFailDetailHtml, 'data-action="publish-channel"')
            && str_contains($autoNoneDetailHtml, '只处理，不发布')
            && str_contains($autoNoneDetailHtml, '高级配置将发布策略改为自动发布')
            && str_contains($w74AdvHtml, 'id="wiz-publish-policy"') && str_contains($w74AdvHtml, '只处理，不发布')
            && str_contains($w74QuickHtml, '创建后默认启用并自动启动')
            && str_contains($autoJs, 'wiz-publish-policy') && str_contains($autoJs, 'publish-channel')
            && str_contains($autoJs, '未发布 · 发布失败') && str_contains($autoJs, '已发布（启动后可访问）')
            && str_contains($autoJs, '重试发布'),
        '2026-12-25 publish state shown in list/detail and wired in wizard/JS',
        json_encode(['list' => str_contains($autoListHtml, '已发布'), 'detail' => str_contains($autoFailDetailHtml, '重试发布')], JSON_UNESCAPED_UNICODE)
    );
    $autoSvcHtml = \Streaming\Http\View::services([
        'services' => [
            [
                'id' => 'auto-svc', 'channel' => 'autopub', 'output' => 'hls', 'kind' => 'HLS',
                'mode' => 'frampp-subpath', 'path' => '/autopub', 'url' => '/autopub/playlist.m3u8',
                'access' => 'intranet', 'status' => 'active', 'published' => true, 'auto_publish' => true,
                'probe' => ['state' => 'valid', 'http_status' => 200],
            ],
            [
                'id' => 'man-svc', 'channel' => 'manual1', 'output' => 'hls', 'kind' => 'HLS',
                'mode' => 'frampp-subpath', 'path' => '/manual1', 'url' => '/manual1/playlist.m3u8',
                'access' => 'intranet', 'status' => 'active', 'published' => true,
                'probe' => ['state' => 'valid', 'http_status' => 200],
            ],
        ],
        'source' => 'publish.json', 'total' => 2, 'active' => 2, 'ports' => 0, 'errors' => 0,
    ], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(
        str_contains($autoSvcHtml, '自动发布') && str_contains($autoSvcHtml, '手动'),
        '2026-12-25 services page marks auto-publish vs manual entries'
    );
    $autoPolicySvcHtml = \Streaming\Http\View::services([
        'services' => [
            [
                'id' => 'auto-policy', 'channel' => 'autopub', 'output' => 'hls', 'kind' => 'HLS',
                'mode' => 'frampp-subpath', 'path' => '/autopub', 'url' => '/autopub/playlist.m3u8',
                'access' => 'public', 'status' => 'active', 'published' => true, 'auto_publish' => true,
                'target' => '/tmp/target-autopub', 'probe' => ['state' => 'valid', 'http_status' => 200],
            ],
            [
                'id' => 'man-policy', 'channel' => 'autopub', 'output' => 'hls', 'kind' => 'HLS',
                'mode' => 'frampp-subpath', 'path' => '/live/autopub', 'url' => '/live/autopub/playlist.m3u8',
                'access' => 'public', 'status' => 'active', 'published' => true,
                'target' => '/tmp/target-autopub', 'probe' => ['state' => 'valid', 'http_status' => 200],
            ],
        ],
        'source' => 'publish.json', 'total' => 2, 'active' => 2, 'ports' => 0, 'errors' => 0,
    ], ['csrf' => 'c', 'user' => 'admin', 'online' => true]);
    check(
        str_contains($autoPolicySvcHtml, '策略跟随手动入口')
            && str_contains($autoJs, '此处修改不会生效')
            && str_contains($autoJs, 'manualConflict'),
        '2026-12-25 UI marks auto entry policy as following manual entry and disables conflicting edit',
        json_encode(['row' => str_contains($autoPolicySvcHtml, '策略跟随手动入口'), 'modal' => str_contains($autoJs, '此处修改不会生效')], JSON_UNESCAPED_UNICODE)
    );

    // 发布路径探测：标准/旧布局与环境变量覆盖；默认不依赖代码里写死的 tva-transcoder.caddy。
    $layoutOldHome = getenv('TVA_FRAMPP_HOME');
    $layoutOldSite = getenv('TVA_CADDY_SITE');
    $layoutFakeHome = $tmp . '/layout-frampp';
    @mkdir($layoutFakeHome . '/etc/caddy.d', 0700, true);
    file_put_contents($layoutFakeHome . '/etc/Caddyfile', "# fake\n");
    file_put_contents($layoutFakeHome . '/etc/caddy.d/live-transcoder.caddy', "# live site\n");
    putenv('TVA_FRAMPP_HOME=' . $layoutFakeHome);
    putenv('TVA_CADDY_SITE');
    $layoutResolved = \Streaming\Kernel\PublishLayout::resolve($root);
    $layoutSync = new \Streaming\Kernel\PublishAccessSync(['paths' => ['root' => $root], 'publish' => []]);
    check(
        ($layoutResolved['frampp_home'] ?? '') === $layoutFakeHome
            && ($layoutResolved['site_fragment'] ?? '') === $layoutFakeHome . '/etc/caddy.d/live-transcoder.caddy'
            && $layoutSync->siteFile() === $layoutFakeHome . '/etc/caddy.d/live-transcoder.caddy'
            && ($layoutResolved['caddyfile'] ?? '') === $layoutFakeHome . '/etc/Caddyfile',
        '2026-12-25 publish layout detects live-transcoder.caddy and env override',
        json_encode(['layout' => $layoutResolved, 'site' => $layoutSync->siteFile()], JSON_UNESCAPED_SLASHES)
    );
    if ($layoutOldHome === false) {
        putenv('TVA_FRAMPP_HOME');
    } else {
        putenv('TVA_FRAMPP_HOME=' . $layoutOldHome);
    }
    if ($layoutOldSite === false) {
        putenv('TVA_CADDY_SITE');
    } else {
        putenv('TVA_CADDY_SITE=' . $layoutOldSite);
    }
    $layoutAppSrc = (string)@file_get_contents($root . '/config/app.php');
    $layoutClassSrc = (string)@file_get_contents($root . '/src/Kernel/PublishLayout.php');
    // 2026-12-25（QA）：/opt/frampp 标准布局分支与安全校验；受保护 config/app.php 不再内嵌探测。
    $layoutCand = $tmp . '/layout-cand';
    @mkdir($layoutCand . '/etc/caddy.d', 0700, true);
    file_put_contents($layoutCand . '/etc/Caddyfile', "# fake std\n");
    $layoutSite = $layoutCand . '/etc/caddy.d/live-transcoder.caddy';
    file_put_contents($layoutSite, "http://:18100 {\n\troot * " . $root . "/public\n}\n");
    $layoutStd = \Streaming\Kernel\PublishLayout::resolve($root, 18100, [$layoutCand]);
    $layoutPort = \Streaming\Kernel\PublishLayout::resolve($root, 18199, [$layoutCand]);
    $layoutMismatchCand = $tmp . '/layout-other';
    @mkdir($layoutMismatchCand . '/etc/caddy.d', 0700, true);
    file_put_contents($layoutMismatchCand . '/etc/caddy.d/live-transcoder.caddy', "http://:18100 {\n\troot * /some/other/prefix/public\n}\n");
    $layoutMismatch = \Streaming\Kernel\PublishLayout::resolve($root, 18100, [$layoutMismatchCand]);
    $layoutNone = \Streaming\Kernel\PublishLayout::resolve($root, 18100, [$tmp . '/layout-no-such']);
    $layoutLegacyHome = dirname($root) . '/tva_run/frampp';
    $layoutOldCfg = [
        'paths' => ['root' => $root],
        'publish' => [
            'frampp_home' => $layoutLegacyHome,
            'site_fragment' => $layoutLegacyHome . '/etc/caddy.d/tva-transcoder.caddy',
            'caddyfile' => $layoutLegacyHome . '/etc/Caddyfile',
            'caddy_bin' => $layoutLegacyHome . '/modules/frankenphp/frankenphp',
            'frampp_bin' => $layoutLegacyHome . '/bin/frampp',
            'port' => 18100,
        ],
    ];
    $layoutOldSync = new \Streaming\Kernel\PublishAccessSync($layoutOldCfg, null, null, null, [$layoutCand]);
    check(
        ($layoutStd['frampp_home'] ?? '') === $layoutCand
            && ($layoutStd['site_fragment'] ?? '') === $layoutSite
            && ($layoutPort['frampp_home'] ?? '') === $layoutLegacyHome
            && ($layoutMismatch['frampp_home'] ?? '') === $layoutLegacyHome
            && ($layoutNone['frampp_home'] ?? '') === $layoutLegacyHome
            && $layoutOldSync->siteFile() === $layoutSite
            && str_contains($layoutClassSrc, '/opt/frampp')
            && str_contains($layoutClassSrc, 'fragmentMatches')
            && !str_contains($layoutAppSrc, 'PublishLayout::resolve'),
        '2026-12-25 publish layout detects standard /opt/frampp installation when env unset',
        json_encode([
            'std' => $layoutStd, 'portMismatch' => $layoutPort['frampp_home'] ?? '',
            'rootMismatch' => $layoutMismatch['frampp_home'] ?? '', 'none' => $layoutNone['frampp_home'] ?? '',
            'oldSyncSite' => $layoutOldSync->siteFile(),
        ], JSON_UNESCAPED_SLASHES)
    );
    // ===== 2026-12-25 QA 复核修复：异步发布失败状态 / 设置变更重建 / 管理边界 / 状态语义 =====
    // A. 真实 defer→pending→finalizer 失败/成功（注入站点组件，走 PublishFinalizer 状态机）。
    $finRoot = $tmp . '/finalizer';
    foreach (['config', 'var/state', 'var/state/caddy', 'public', 'media', 'tvlist'] as $finDir) {
        @mkdir($finRoot . '/' . $finDir, 0700, true);
    }
    $finSite = $finRoot . '/site.caddy';
    file_put_contents($finSite, "http://:18100 {\n\troute {\n\t\trespond \"ok\"\n\t}\n}\n");
    $finCaddy = $finRoot . '/caddy-bin';
    $finFrampp = $finRoot . '/frampp-bin';
    file_put_contents($finCaddy, "#!/bin/sh\n");
    file_put_contents($finFrampp, "#!/bin/sh\n");
    $finConfig = [
        'paths' => [
            'root' => $finRoot,
            'config' => $finRoot . '/config',
            'tvlist' => $finRoot . '/tvlist',
            'media' => $finRoot . '/media',
            'logs' => $finRoot . '/logs',
            'state' => $finRoot . '/state.sqlite',
        ],
        'storage' => ['tmpfs' => ['serviceRoot' => 'svc-fin', 'preferMount' => '']],
        'publish' => [
            'site_fragment' => $finSite,
            'caddyfile' => $finRoot . '/Caddyfile',
            'caddy_bin' => $finCaddy,
            'frampp_bin' => $finFrampp,
            'rules_dir' => $finRoot . '/var/state/caddy',
            'port' => 18100,
        ],
    ];
    $finStore = \Streaming\Infrastructure\StateStore::open($finRoot . '/state.sqlite');
    $finStore->upsertChannel('finchan', 'transcode', 'd', true, 'finchan');
    $finRegistry = new \Streaming\Kernel\PublishRegistry($finRoot . '/config/publish.json');
    $finEntry = [
        'id' => 'auto-fin', 'channel' => 'finchan', 'channel_id' => 'finchan', 'output' => 'hls',
        'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/finchan',
        'url' => '/finchan/playlist.m3u8', 'target' => $finRoot . '/media/finchan',
        'access' => 'intranet', 'allow' => [], 'deny' => [], 'status' => 'pending',
        'auto_publish' => true, 'apply_state' => 'applying',
    ];
    $finRegistry->upsert($finEntry);
    $finRegistry->saveMappingState(['applied' => false, 'pending' => true, 'at' => time(), 'error' => '', 'error_code' => '']);
    $finRegistry->bumpGeneration();
    $finRestartExit = 1;
    $finRun = static function (array $command) use (&$finRestartExit): array {
        if (in_array('validate', $command, true)) {
            return ['exit' => 0, 'out' => '', 'err' => ''];
        }
        return ['exit' => $finRestartExit, 'out' => '', 'err' => 'forced restart failure'];
    };
    $finHttp = static function (string $url): array {
        return ['status' => 200, 'body' => ''];
    };
    $finNoSleep = static function (int $us): void {};
    $finSync = new \Streaming\Kernel\PublishAccessSync($finConfig, $finRun, $finHttp, $finNoSleep);
    $finBuilder = static function () use ($finEntry): array {
        return [$finEntry];
    };
    $finOriginalSite = (string)file_get_contents($finSite);
    $finFinalizer = new \Streaming\Kernel\PublishFinalizer($finConfig, $finStore, $finRegistry, $finSync, $finBuilder);
    // 先把 defer 阶段走一遍：只写片段+校验并返回 pending（真实控制面路径）。
    $finDeferred = $finSync->sync([$finEntry], false, true);
    check(
        ($finDeferred['pending'] ?? false) === true && ($finDeferred['applied'] ?? true) === false
            && str_contains((string)file_get_contents($finSite), \Streaming\Kernel\PublishFragment::REGION_BEGIN),
        '2026-12-25 deferred publish sync returns pending before finalizer',
        json_encode($finDeferred, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $finFail = $finFinalizer->run(['id' => 'mapping', 'self_test' => false, 'backup' => (string)($finDeferred['backup'] ?? '')]);
    $finMapFail = $finRegistry->mappingState();
    $finEntryFail = $finRegistry->find('auto-fin');
    $finSiteAfterFail = (string)file_get_contents($finSite);
    $finKernel = new \Streaming\Http\HttpKernel(
        $finConfig, $finStore, $autoEngine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19994'), $autoContext, null, null
    );
    $finStateMethod = new ReflectionMethod($finKernel, 'publishStateFor');
    $finStateFail = (array)$finStateMethod->invoke($finKernel, 'finchan', ['urls' => ['/finchan/playlist.m3u8']], 'auto');
    check(
        ($finFail['ok'] ?? true) === false
            && ($finMapFail['applied'] ?? true) === false
            && ($finMapFail['pending'] ?? true) === false
            && str_contains((string)($finMapFail['error'] ?? ''), '发布服务未能重新加载')
            && ($finEntryFail['apply_state'] ?? '') === 'failed'
            && str_contains((string)($finEntryFail['apply_error'] ?? ''), '发布服务未能重新加载')
            && $finSiteAfterFail === $finOriginalSite
            && !str_contains($finSiteAfterFail, \Streaming\Kernel\PublishFragment::REGION_BEGIN)
            && ($finStateFail['status'] ?? '') === 'error'
            && ($finStateFail['state'] ?? '') === 'failed'
            && str_contains((string)($finStateFail['reason'] ?? ''), '发布服务未能重新加载')
            && ($finStateFail['retryable'] ?? false) === true,
        '2026-12-25 finalizer failure restores original site and updates failure state',
        json_encode(['run' => $finFail, 'mapping' => $finMapFail, 'entry' => $finEntryFail, 'state' => $finStateFail, 'siteRestored' => $finSiteAfterFail === $finOriginalSite], JSON_UNESCAPED_UNICODE)
    );
    $finRestartExit = 0;
    $finSuccessful = $finFinalizer->run(['id' => 'mapping', 'self_test' => false, 'backup' => (string)($finDeferred['backup'] ?? '')]);
    $finMapOk = $finRegistry->mappingState();
    $finEntryOk = $finRegistry->find('auto-fin');
    $finSiteAfterOk = (string)file_get_contents($finSite);
    $finStateOk = (array)$finStateMethod->invoke($finKernel, 'finchan', ['urls' => ['/finchan/playlist.m3u8']], 'auto');
    check(
        ($finSuccessful['ok'] ?? false) === true
            && str_contains($finSiteAfterOk, \Streaming\Kernel\PublishFragment::REGION_BEGIN)
            && ($finMapOk['applied'] ?? false) === true
            && ($finMapOk['pending'] ?? true) === false
            && ($finMapOk['error'] ?? 'x') === ''
            && ($finEntryOk['apply_state'] ?? '') === 'applied'
            && ($finStateOk['status'] ?? '') === 'published'
            && ($finStateOk['state'] ?? '') === 'published'
            && ($finStateOk['published'] ?? false) === true,
        '2026-12-25 finalizer success clears failure and restores published state',
        json_encode(['mapping' => $finMapOk, 'entry' => $finEntryOk, 'state' => $finStateOk, 'siteMapped' => str_contains($finSiteAfterOk, \Streaming\Kernel\PublishFragment::REGION_BEGIN)], JSON_UNESCAPED_UNICODE)
    );
    // 自测失败同样必须恢复发布前原始片段（restart 成功但访问策略自测失败）。
    file_put_contents($finSite, $finOriginalSite);
    $finRegistry->saveMappingState(['applied' => false, 'pending' => true, 'at' => time(), 'error' => '', 'error_code' => '']);
    $finRegistry->bumpGeneration();
    $finDeferredSelf = $finSync->sync([$finEntry], false, true);
    $finHttp403 = static function (string $url): array {
        return ['status' => 403, 'body' => ''];
    };
    $finSelfSync = new \Streaming\Kernel\PublishAccessSync($finConfig, $finRun, $finHttp403, $finNoSleep);
    $finSelfFail = (new \Streaming\Kernel\PublishFinalizer($finConfig, $finStore, $finRegistry, $finSelfSync, $finBuilder))
        ->run(['id' => 'mapping', 'self_test' => true, 'backup' => (string)($finDeferredSelf['backup'] ?? '')]);
    $finSiteAfterSelfFail = (string)file_get_contents($finSite);
    $finMapSelfFail = $finRegistry->mappingState();
    check(
        ($finSelfFail['ok'] ?? true) === false
            && $finSiteAfterSelfFail === $finOriginalSite
            && !str_contains($finSiteAfterSelfFail, \Streaming\Kernel\PublishFragment::REGION_BEGIN)
            && ($finMapSelfFail['pending'] ?? true) === false
            && str_contains((string)($finMapSelfFail['error'] ?? ''), '自测失败'),
        '2026-12-25 finalizer self-test failure restores original site',
        json_encode(['run' => $finSelfFail, 'mapping' => $finMapSelfFail, 'siteRestored' => $finSiteAfterSelfFail === $finOriginalSite], JSON_UNESCAPED_UNICODE)
    );
    // Spawn 失败：恢复原始站点片段，返回失败状态（不能报已发布）。
    $spawnBase = $tmp . '/spawnfail';
    foreach (['config', 'tvlist', 'media/root', 'var/state'] as $spawnDir) {
        @mkdir($spawnBase . '/' . $spawnDir, 0700, true);
    }
    $spawnSite = $spawnBase . '/site.caddy';
    $spawnOriginal = "http://:18100 {\n\troute {\n\t\trespond \"ok\"\n\t}\n}\n";
    file_put_contents($spawnSite, $spawnOriginal);
    $spawnBackup = $spawnBase . '/orig-backup';
    @mkdir($spawnBackup, 0700, true);
    file_put_contents($spawnBackup . '/site.caddy', $spawnOriginal);
    $spawnRegistry = new \Streaming\Kernel\PublishRegistry($spawnBase . '/config/publish.json');
    $spawnRegistry->saveSettings(['defaultPath' => '/', 'root' => $spawnBase . '/media/root', 'aliases' => [], 'port' => 0]);
    $spawnConfig = $autoConfig;
    $spawnConfig['paths']['config'] = $spawnBase . '/config';
    $spawnConfig['paths']['tvlist'] = $spawnBase . '/tvlist';
    $spawnConfig['paths']['media'] = $spawnBase . '/media';
    $spawnConfig['paths']['logs'] = $spawnBase . '/logs';
    $spawnConfig['paths']['root'] = $spawnBase;
    $spawnConfig['publish'] = array_merge(is_array($autoConfig['publish'] ?? null) ? $autoConfig['publish'] : [], [
        'site_fragment' => $spawnSite,
        'caddy_bin' => $spawnBase . '/missing-caddy',
        'frampp_bin' => $spawnBase . '/missing-frampp',
        'rules_dir' => $spawnBase . '/var/state/caddy',
        'port' => 18100,
    ]);
    $spawnSync = static function (array $entries, bool $selfTest, array $publishSettings) use ($spawnSite, $spawnBackup, $spawnOriginal): array {
        // 模拟 defer 已写入新片段（带映射区），原始片段保存在 backup。
        file_put_contents($spawnSite, "http://:18100 {\n\troute {\n\t\t# " . \Streaming\Kernel\PublishFragment::REGION_BEGIN . "\n\t\trespond \"new\"\n\t}\n}\n");
        return [
            'pending' => true, 'applied' => false, 'mode' => 'access_filter',
            'groups' => count($entries), 'backup' => $spawnBackup, 'stream_site' => '',
        ];
    };
    $spawnServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19991', $store, $autoEngine, $autoSup, $autoContext, $spawnConfig, $spawnSync, null
    );
    $spawnGenBefore = $spawnRegistry->generation();
    $spawnSave = $spawnServer->handle([
        'request_id' => 'spawn-fail-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'spawnfail', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $spawnState = $spawnRegistry->mappingState();
    $spawnEntry = null;
    foreach ($spawnRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'spawnfail' && !empty($candidateEntry['auto_publish'])) {
            $spawnEntry = $candidateEntry;
        }
    }
    $spawnSiteAfter = (string)file_get_contents($spawnSite);
    check(
        ($spawnSave['ok'] ?? false) === true
            && ($spawnSave['data']['publish']['ok'] ?? true) === false
            && ($spawnSave['data']['publish']['status'] ?? '') === 'error'
            && ($spawnSave['data']['publish']['state'] ?? '') === 'failed'
            && str_contains((string)($spawnSave['data']['publish']['reason'] ?? ''), '无法启动发布生效任务')
            && is_file($spawnBase . '/tvlist/spawnfail.tvlist')
            && $spawnSiteAfter === $spawnOriginal
            && !str_contains($spawnSiteAfter, \Streaming\Kernel\PublishFragment::REGION_BEGIN)
            && ($spawnState['pending'] ?? true) === false
            && ($spawnState['applied'] ?? true) === false
            && str_contains((string)($spawnState['error'] ?? ''), '无法启动发布生效任务')
            && is_array($spawnEntry)
            && ($spawnEntry['apply_state'] ?? '') === 'failed'
            && $spawnRegistry->generation() === $spawnGenBefore,
        '2026-12-25 finalizer spawn failure restores site and returns error instead of published',
        json_encode(['publish' => $spawnSave['data']['publish'] ?? $spawnSave['message'] ?? null, 'mapping' => $spawnState, 'entry' => $spawnEntry, 'siteRestored' => $spawnSiteAfter === $spawnOriginal], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 其余发布写路径在 spawn 失败时也必须返回失败（不能报 removed/applied/ok 成功）。
    $spawnNoneRaw = $autoRaw . "#publish.policy none\n";
    $spawnNoneSwitch = $spawnServer->handle([
        'request_id' => 'spawn-fail-none', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'spawnfail', 'raw' => $spawnNoneRaw, 'if_digest' => (string)($spawnSave['data']['digest'] ?? '')],
    ]);
    $spawnAutoAfterNone = null;
    foreach ($spawnRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'spawnfail' && !empty($candidateEntry['auto_publish'])) {
            $spawnAutoAfterNone = $candidateEntry;
        }
    }
    check(
        ($spawnNoneSwitch['ok'] ?? false) === true
            && ($spawnNoneSwitch['data']['publish']['ok'] ?? true) === false
            && ($spawnNoneSwitch['data']['publish']['status'] ?? '') === 'error'
            && str_contains((string)($spawnNoneSwitch['data']['publish']['reason'] ?? ''), '无法启动发布生效任务')
            && is_array($spawnAutoAfterNone)
            && ($spawnAutoAfterNone['apply_state'] ?? '') === 'failed'
            && (string)file_get_contents($spawnSite) === $spawnOriginal
            && str_contains((string)($spawnRegistry->mappingState()['error'] ?? ''), '无法启动发布生效任务'),
        '2026-12-25 process-only switch finalizer spawn failure returns error and restores entry/site',
        json_encode(['publish' => $spawnNoneSwitch['data']['publish'] ?? $spawnNoneSwitch['code'] ?? null, 'entry' => $spawnAutoAfterNone], JSON_UNESCAPED_UNICODE)
    );
    $spawnManual = $spawnServer->handle([
        'request_id' => 'spawn-fail-manual-save', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => ['channel' => 'spawnfail', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'access' => 'intranet'],
    ]);
    $spawnManualEntry = null;
    foreach ($spawnRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'spawnfail' && empty($candidateEntry['auto_publish'])) {
            $spawnManualEntry = $candidateEntry;
        }
    }
    $spawnApplyFail = $spawnServer->handle([
        'request_id' => 'spawn-fail-apply', 'actor' => 'test', 'action' => 'publish.apply',
        'payload' => ['id' => (string)($spawnManualEntry['id'] ?? '')],
    ]);
    $spawnDeleteFail = $spawnServer->handle([
        'request_id' => 'spawn-fail-delete', 'actor' => 'test', 'action' => 'publish.delete',
        'payload' => ['id' => (string)($spawnManualEntry['id'] ?? '')],
    ]);
    $spawnManualAfter = $spawnRegistry->find((string)($spawnManualEntry['id'] ?? ''));
    check(
        ($spawnManual['ok'] ?? true) === false
            && ($spawnManual['code'] ?? '') === 'publish.apply_failed'
            && is_array($spawnManualEntry)
            && ($spawnManualEntry['apply_state'] ?? '') === 'failed'
            && ($spawnApplyFail['ok'] ?? true) === false
            && ($spawnApplyFail['code'] ?? '') === 'publish.apply_failed'
            && ($spawnDeleteFail['ok'] ?? true) === false
            && ($spawnDeleteFail['code'] ?? '') === 'publish.apply_failed'
            && is_array($spawnManualAfter)
            && (string)file_get_contents($spawnSite) === $spawnOriginal,
        '2026-12-25 manual publish/save/apply/delete return error on finalizer spawn failure',
        json_encode([
            'save' => [$spawnManual['ok'] ?? null, $spawnManual['code'] ?? null],
            'apply' => [$spawnApplyFail['ok'] ?? null, $spawnApplyFail['code'] ?? null],
            'delete' => [$spawnDeleteFail['ok'] ?? null, $spawnDeleteFail['code'] ?? null],
            'entry' => $spawnManualEntry, 'entryAfter' => $spawnManualAfter,
        ], JSON_UNESCAPED_UNICODE)
    );

    // B. 发布代次：finalizer 执行期间若有新请求，旧 finalizer 不得覆盖新 pending 状态。
    $finRegistry->saveMappingState(['applied' => false, 'pending' => true, 'at' => time(), 'error' => '', 'error_code' => '']);
    $finRegistry->bumpGeneration();
    $finRunBump = static function (array $command) use (&$finRegistry): array {
        if (in_array('restart', $command, true)) {
            $finRegistry->bumpGeneration();
        }
        return ['exit' => 0, 'out' => '', 'err' => ''];
    };
    $finBumpSync = new \Streaming\Kernel\PublishAccessSync($finConfig, $finRunBump, $finHttp, $finNoSleep);
    $finSup = (new \Streaming\Kernel\PublishFinalizer($finConfig, $finStore, $finRegistry, $finBumpSync, $finBuilder))
        ->run(['id' => 'mapping', 'self_test' => false]);
    $finMapSup = $finRegistry->mappingState();
    check(
        ($finSup['superseded'] ?? false) === true
            && ($finMapSup['pending'] ?? false) === true,
        '2026-12-25 finalizer skips state write when a newer publish generation superseded it',
        json_encode(['sup' => $finSup, 'mapping' => $finMapSup], JSON_UNESCAPED_UNICODE)
    );
    // 队列中的旧 finalizer（payload 代次低于当前代次）必须直接跳过，不重复 apply/restart。
    $finRegistry->bumpGeneration();
    $finCurrentGen = $finRegistry->generation();
    $finStaleGen = max(1, $finCurrentGen - 1);
    $finRunCount = 0;
    $finCountRun = static function (array $command) use (&$finRunCount): array {
        $finRunCount++;
        return ['exit' => 0, 'out' => '', 'err' => ''];
    };
    $finCountSync = new \Streaming\Kernel\PublishAccessSync($finConfig, $finCountRun, $finHttp, $finNoSleep);
    $finRegistry->saveMappingState(['applied' => false, 'pending' => true, 'at' => time(), 'error' => '', 'error_code' => '']);
    $finStale = (new \Streaming\Kernel\PublishFinalizer($finConfig, $finStore, $finRegistry, $finCountSync, $finBuilder))
        ->run(['id' => 'mapping', 'self_test' => false, 'generation' => $finStaleGen]);
    check(
        ($finStale['superseded'] ?? false) === true
            && $finRunCount === 0
            && ($finRegistry->mappingState()['pending'] ?? false) === true,
        '2026-12-25 queued finalizer skips when payload generation is older than current',
        json_encode(['run' => $finStale, 'runCalls' => $finRunCount, 'gen' => [$finStaleGen, $finCurrentGen]], JSON_UNESCAPED_UNICODE)
    );

    // C. 全局服务访问设置变更：重建自动入口，旧前缀失效且无重复映射。
    $autoDigest0 = (string)($autoServer->handle(['request_id' => 'set-d0', 'actor' => 'test', 'action' => 'publish.settings', 'payload' => []])['data']['digest'] ?? '');
    $autoSettingsPath = $autoServer->handle([
        'request_id' => 'set-path', 'actor' => 'test', 'action' => 'publish.settings.save',
        'payload' => ['defaultPath' => '/live', 'root' => $autoRoot, 'aliases' => [], 'if_digest' => $autoDigest0],
    ]);
    $autoSyncAfterPath = (array)($autoSyncCalls[count($autoSyncCalls) - 1] ?? []);
    $autoPathCount = 0;
    $autoPathValue = '';
    foreach ($autoSyncAfterPath as $se) {
        if (is_array($se) && ($se['channel'] ?? '') === 'autopub' && ($se['mode'] ?? '') === 'frampp-subpath') {
            $autoPathCount++;
            $autoPathValue = (string)($se['path'] ?? '');
        }
    }
    $autoEntryAfterPath = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autopub' && !empty($candidateEntry['auto_publish'])) {
            $autoEntryAfterPath = $candidateEntry;
        }
    }
    check(
        ($autoSettingsPath['ok'] ?? false) === true
            && $autoPathCount === 1
            && $autoPathValue === '/live/' . $autoChannelId
            && is_array($autoEntryAfterPath)
            && ($autoEntryAfterPath['path'] ?? '') === '/live/' . $autoChannelId
            && ($autoEntryAfterPath['url'] ?? '') === '/live/' . $autoChannelId . '/playlist.m3u8',
        '2026-12-25 publish settings defaultPath change rebuilds auto entry without duplicate mappings',
        json_encode(['settings' => $autoSettingsPath['data'] ?? $autoSettingsPath['code'] ?? null, 'count' => $autoPathCount, 'path' => $autoPathValue, 'entry' => $autoEntryAfterPath], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $autoDigest1 = (string)($autoSettingsPath['data']['digest'] ?? '');
    $autoRoot2 = $autoBase . '/media/root2';
    @mkdir($autoRoot2, 0700, true);
    $autoSettingsRoot = $autoServer->handle([
        'request_id' => 'set-root', 'actor' => 'test', 'action' => 'publish.settings.save',
        'payload' => ['defaultPath' => '/', 'root' => $autoRoot2, 'aliases' => [], 'if_digest' => $autoDigest1],
    ]);
    $autoSyncAfterRoot = (array)($autoSyncCalls[count($autoSyncCalls) - 1] ?? []);
    $autoRootEntry = null;
    $autoRootMapped = 0;
    $autoFollowId = 'autofail';
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autofail' && !empty($candidateEntry['auto_publish'])) {
            $autoFollowId = (string)($candidateEntry['channel_id'] ?? 'autofail');
        }
    }
    foreach ($autoSyncAfterRoot as $se) {
        if (is_array($se) && ($se['channel'] ?? '') === 'autofail' && ($se['mode'] ?? '') === 'frampp-subpath') {
            $autoRootMapped++;
            $autoRootEntry = $se;
        }
    }
    check(
        ($autoSettingsRoot['ok'] ?? false) === true
            && $autoRootMapped === 1
            && is_array($autoRootEntry)
            && ($autoRootEntry['path'] ?? '') === '/' . $autoFollowId
            && str_starts_with((string)($autoRootEntry['target'] ?? ''), $autoRoot2 . '/'),
        '2026-12-25 publish settings root change moves mapping target and removes old mapping',
        json_encode(['settings' => $autoSettingsRoot['data'] ?? $autoSettingsRoot['code'] ?? null, 'count' => $autoRootMapped, 'entry' => $autoRootEntry], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // D. 历史频道无自动入口：切换 none / 删除频道仍重新应用并移除派生映射。
    $legacyNoneRaw = $autoRaw . "#publish.policy none\n";
    $autoLegacySave = $autoServer->handle([
        'request_id' => 'legacy-none-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'legacynone', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $legacyEntryId = '';
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'legacynone' && !empty($candidateEntry['auto_publish'])) {
            $legacyEntryId = (string)($candidateEntry['id'] ?? '');
        }
    }
    $autoRegistry->delete($legacyEntryId);
    $autoRegistry->clearAutoSuppression('legacynone');
    $autoLegacyBefore = count($autoSyncCalls);
    $autoLegacyNone = $autoServer->handle([
        'request_id' => 'legacy-none-switch', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'legacynone', 'raw' => $legacyNoneRaw, 'if_digest' => (string)($autoLegacySave['data']['digest'] ?? '')],
    ]);
    $autoLegacyNoneEntries = (array)($autoSyncCalls[count($autoSyncCalls) - 1] ?? []);
    $autoLegacyNoneMapped = false;
    foreach ($autoLegacyNoneEntries as $se) {
        if (is_array($se) && ($se['channel'] ?? '') === 'legacynone') {
            $autoLegacyNoneMapped = true;
        }
    }
    check(
        ($autoLegacySave['ok'] ?? false) === true
            && ($autoLegacyNone['ok'] ?? false) === true
            && count($autoSyncCalls) > $autoLegacyBefore
            && !$autoLegacyNoneMapped,
        '2026-12-25 switching process-only for channel without auto entry still re-applies mapping',
        json_encode(['save' => $autoLegacySave['data']['publish'] ?? null, 'switch' => $autoLegacyNone['data']['publish'] ?? null, 'mapped' => $autoLegacyNoneMapped], JSON_UNESCAPED_UNICODE)
    );
    $autoDelLegacySave = $autoServer->handle([
        'request_id' => 'legacy-del-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'legacydel', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $legacyDelId = '';
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'legacydel' && !empty($candidateEntry['auto_publish'])) {
            $legacyDelId = (string)($candidateEntry['id'] ?? '');
        }
    }
    $autoRegistry->delete($legacyDelId);
    $autoRegistry->clearAutoSuppression('legacydel');
    $autoLegacyDelBefore = count($autoSyncCalls);
    $autoLegacyDel = $autoServer->handle([
        'request_id' => 'legacy-del', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => 'legacydel'],
    ]);
    $autoLegacyDelEntries = (array)($autoSyncCalls[count($autoSyncCalls) - 1] ?? []);
    $autoLegacyDelMapped = false;
    foreach ($autoLegacyDelEntries as $se) {
        if (is_array($se) && ($se['channel'] ?? '') === 'legacydel') {
            $autoLegacyDelMapped = true;
        }
    }
    check(
        ($autoDelLegacySave['ok'] ?? false) === true
            && ($autoLegacyDel['ok'] ?? false) === true
            && count($autoSyncCalls) > $autoLegacyDelBefore
            && !$autoLegacyDelMapped,
        '2026-12-25 deleting channel without auto entry still re-applies and removes derived mapping',
        json_encode(['delete' => $autoLegacyDel['data']['publish'] ?? null, 'mapped' => $autoLegacyDelMapped], JSON_UNESCAPED_UNICODE)
    );

    // E. 自动入口：编辑默认前缀保留来源、删除后抑制重建、访问策略继承手动入口。
    $autoManageSave = $autoServer->handle([
        'request_id' => 'auto-manage-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'automanage', 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $autoManageEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'automanage' && !empty($candidateEntry['auto_publish'])) {
            $autoManageEntry = $candidateEntry;
        }
    }
    $autoManageEdit = $autoServer->handle([
        'request_id' => 'auto-manage-edit', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => [
            'id' => (string)($autoManageEntry['id'] ?? ''), 'channel' => 'automanage',
            'output' => (string)($autoManageEntry['output'] ?? ''), 'kind' => 'HLS',
            'mode' => 'frampp-subpath', 'path' => (string)($autoManageEntry['path'] ?? ''),
            'access' => 'intranet',
        ],
    ]);
    $autoManageEdited = $autoRegistry->find((string)($autoManageEntry['id'] ?? ''));
    check(
        ($autoManageSave['ok'] ?? false) === true && is_array($autoManageEntry)
            && ($autoManageEdit['ok'] ?? false) === true
            && is_array($autoManageEdited)
            && !empty($autoManageEdited['auto_publish'])
            && ($autoManageEdited['path'] ?? '') === (string)($autoManageEntry['path'] ?? ''),
        '2026-12-25 editing auto entry with default prefix keeps auto source and path',
        json_encode(['edit' => $autoManageEdit['data'] ?? $autoManageEdit['code'] ?? null, 'entry' => $autoManageEdited], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 手动入口 public 策略被后续自动入口继承。
    $autoPublicChannel = 'autopub2';
    $autoPublicSave = $autoServer->handle([
        'request_id' => 'auto-public-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => $autoPublicChannel, 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $autoPublicId = '';
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === $autoPublicChannel && !empty($candidateEntry['auto_publish'])) {
            $autoPublicId = (string)($candidateEntry['channel_id'] ?? '');
        }
    }
    $autoPublicManual = $autoServer->handle([
        'request_id' => 'auto-public-manual', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => [
            'channel' => $autoPublicChannel, 'output' => 'hls', 'kind' => 'HLS',
            'mode' => 'frampp-subpath', 'access' => 'public',
        ],
    ]);
    $autoPublicRetry = $autoServer->handle([
        'request_id' => 'auto-public-retry', 'actor' => 'test', 'action' => 'publish.channel',
        'payload' => ['channel' => $autoPublicChannel],
    ]);
    $autoPublicEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === $autoPublicChannel && !empty($candidateEntry['auto_publish'])) {
            $autoPublicEntry = $candidateEntry;
        }
    }
    check(
        ($autoPublicSave['ok'] ?? false) === true
            && ($autoPublicManual['ok'] ?? false) === true
            && ($autoPublicRetry['ok'] ?? false) === true
            && $autoPublicId !== ''
            && is_array($autoPublicEntry)
            && ($autoPublicEntry['access'] ?? '') === 'public',
        '2026-12-25 auto entry inherits explicit access policy from same-channel manual entry',
        json_encode(['retry' => $autoPublicRetry['data'] ?? $autoPublicRetry['code'] ?? null, 'entry' => $autoPublicEntry], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 手动入口存在时编辑自动入口：自动入口保存自己的策略，手动入口在派生层优先。
    $autoPublicEditConflict = $autoServer->handle([
        'request_id' => 'auto-public-edit-conflict', 'actor' => 'test', 'action' => 'publish.save',
        'payload' => [
            'id' => (string)($autoPublicEntry['id'] ?? ''),
            'channel' => $autoPublicChannel, 'output' => (string)($autoPublicEntry['output'] ?? ''),
            'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => (string)($autoPublicEntry['path'] ?? ''),
            'access' => 'intranet',
        ],
    ]);
    $autoPublicEntryConflict = $autoRegistry->find((string)($autoPublicEntry['id'] ?? ''));
    $autoManualAfterEdit = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === $autoPublicChannel && empty($candidateEntry['auto_publish'])
            && ($candidateEntry['mode'] ?? '') === 'frampp-subpath') {
            $autoManualAfterEdit = $candidateEntry;
        }
    }
    check(
        ($autoPublicEditConflict['ok'] ?? false) === true
            && is_array($autoPublicEntryConflict)
            && ($autoPublicEntryConflict['access'] ?? '') === 'intranet'
            && is_array($autoManualAfterEdit)
            && ($autoManualAfterEdit['access'] ?? '') === 'public',
        '2026-12-28 editing auto access keeps its own policy while manual entry stays effective',
        json_encode(['edit' => $autoPublicEditConflict['data']['entry'] ?? $autoPublicEditConflict['code'] ?? null, 'entry' => $autoPublicEntryConflict, 'manual' => $autoManualAfterEdit], JSON_UNESCAPED_UNICODE)
    );
    // 删除手动 public 入口后恢复自动入口自身策略（前述编辑已把自动策略设为 intranet）；派生映射也回到 intranet。
    $autoPublicManualId = (string)($autoPublicManual['data']['entry']['id'] ?? '');
    $autoRevokeDelete = $autoServer->handle([
        'request_id' => 'auto-public-revoke', 'actor' => 'test', 'action' => 'publish.delete',
        'payload' => ['id' => $autoPublicManualId],
    ]);
    $autoPublicEntryAfter = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === $autoPublicChannel && !empty($candidateEntry['auto_publish'])) {
            $autoPublicEntryAfter = $candidateEntry;
        }
    }
    $autoRevokeSync = (array)($autoSyncCalls[count($autoSyncCalls) - 1] ?? []);
    $autoRevokeAccess = [];
    foreach ($autoRevokeSync as $se) {
        if (is_array($se) && ($se['channel'] ?? '') === $autoPublicChannel && ($se['mode'] ?? '') === 'frampp-subpath') {
            $autoRevokeAccess[] = (string)($se['access'] ?? '');
        }
    }
    check(
        $autoPublicManualId !== ''
            && ($autoRevokeDelete['ok'] ?? false) === true
            && is_array($autoPublicEntryAfter)
            && ($autoPublicEntryAfter['access'] ?? '') === 'intranet'
            && $autoRevokeAccess !== []
            && array_unique($autoRevokeAccess) === ['intranet'],
        '2026-12-28 deleting manual public entry restores auto entry own policy',
        json_encode(['delete' => $autoRevokeDelete['data'] ?? $autoRevokeDelete['code'] ?? null, 'entry' => $autoPublicEntryAfter, 'access' => $autoRevokeAccess], JSON_UNESCAPED_UNICODE)
    );
    // 删除自动入口：立即重新应用并抑制自动映射重建；频道下次保存/重试再重建。
    $autoDelAutoBefore = count($autoSyncCalls);
    $autoDelAuto = $autoServer->handle([
        'request_id' => 'auto-del-entry', 'actor' => 'test', 'action' => 'publish.delete',
        'payload' => ['id' => (string)($autoManageEntry['id'] ?? '')],
    ]);
    $autoDelAutoEntries = (array)($autoSyncCalls[count($autoSyncCalls) - 1] ?? []);
    $autoDelAutoMapped = false;
    foreach ($autoDelAutoEntries as $se) {
        if (is_array($se) && ($se['channel'] ?? '') === 'automanage') {
            $autoDelAutoMapped = true;
        }
    }
    $autoDelAutoSuppressed = $autoRegistry->suppressedChannels();
    $autoRecreate = $autoServer->handle([
        'request_id' => 'auto-recreate', 'actor' => 'test', 'action' => 'publish.channel',
        'payload' => ['channel' => 'automanage'],
    ]);
    $autoRecreatedEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'automanage' && !empty($candidateEntry['auto_publish'])) {
            $autoRecreatedEntry = $candidateEntry;
        }
    }
    check(
        ($autoDelAuto['ok'] ?? false) === true
            && count($autoSyncCalls) > $autoDelAutoBefore
            && !$autoDelAutoMapped
            && !empty($autoDelAutoSuppressed['automanage'])
            && ($autoRecreate['ok'] ?? false) === true
            && is_array($autoRecreatedEntry)
            && empty($autoRegistry->suppressedChannels()['automanage']),
        '2026-12-25 deleting auto entry removes mapping immediately and channel retry rebuilds it',
        json_encode(['deleted' => $autoDelAuto['data'] ?? $autoDelAuto['code'] ?? null, 'mapped' => $autoDelAutoMapped, 'suppressed' => array_keys($autoDelAutoSuppressed), 'recreated' => is_array($autoRecreatedEntry)], JSON_UNESCAPED_UNICODE)
    );

    // F. 状态语义：policy=none 有手动入口且映射已应用时不算 process_only；较早失败不覆盖后续成功。
    $stCfg = $autoConfig;
    $stCfg['paths']['config'] = $autoBase . '/state-config';
    @mkdir($stCfg['paths']['config'], 0700, true);
    $stRegistry = new \Streaming\Kernel\PublishRegistry($stCfg['paths']['config'] . '/publish.json');
    $stRegistry->upsert([
        'id' => 'man-none', 'channel' => 'mannone', 'channel_id' => 'mannone', 'output' => 'hls',
        'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/mannone',
        'url' => '/live/mannone/playlist.m3u8', 'target' => $autoRoot . '/mannone',
        'access' => 'public', 'allow' => [], 'deny' => [], 'status' => 'pending',
    ]);
    $stRegistry->upsert([
        'id' => 'auto-stale', 'channel' => 'stalefail', 'channel_id' => 'stalefail', 'output' => 'hls',
        'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/stalefail',
        'url' => '/stalefail/playlist.m3u8', 'target' => $autoRoot . '/stalefail',
        'access' => 'intranet', 'allow' => [], 'deny' => [], 'status' => 'pending',
        'auto_publish' => true, 'apply_state' => 'applied',
    ]);
    $stRegistry->saveMappingState(['applied' => true, 'pending' => false, 'at' => time(), 'error' => '', 'error_code' => '']);
    $stKernel = new \Streaming\Http\HttpKernel(
        $stCfg, $store, $autoEngine,
        new \Streaming\Control\ControlClient('tcp://127.0.0.1:19994'), $autoContext, null, null
    );
    $stStateMethod = new ReflectionMethod($stKernel, 'publishStateFor');
    $stNoneManual = (array)$stStateMethod->invoke($stKernel, 'mannone', ['urls' => ['/live/mannone/playlist.m3u8']], 'none');
    $store->addEvent(null, 'stalefail', 'publish.auto_failed', null, 'FAILED', 'control', 'forced old failure');
    $store->addEvent(null, '', 'publish.mapping_applied', null, 'applied', 'control', 'manual fix');
    $stRecovered = (array)$stStateMethod->invoke($stKernel, 'stalefail', ['urls' => ['/stalefail/playlist.m3u8']], 'auto');
    $store->addEvent(null, 'stalefail', 'publish.auto_failed', null, 'FAILED', 'control', 'forced new failure');
    $stFailed = (array)$stStateMethod->invoke($stKernel, 'stalefail', ['urls' => ['/stalefail/playlist.m3u8']], 'auto');
    check(
        ($stNoneManual['policy'] ?? '') === 'none'
            && ($stNoneManual['status'] ?? '') === 'published'
            && ($stNoneManual['published'] ?? false) === true
            && ($stNoneManual['state'] ?? '') === 'published',
        '2026-12-25 policy none with applied manual entry reports published instead of process_only',
        json_encode($stNoneManual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    check(
        ($stRecovered['status'] ?? '') === 'published' && ($stRecovered['published'] ?? false) === true
            && ($stFailed['status'] ?? '') === 'error'
            && str_contains((string)($stFailed['reason'] ?? ''), 'forced new failure'),
        '2026-12-25 newer success clears old auto failure and a newer failure overrides success',
        json_encode(['recovered' => $stRecovered, 'failed' => $stFailed], JSON_UNESCAPED_UNICODE)
    );
    // 策略 none 清理失败不能隐藏；手动删除自动入口后显示未发布/可重试；pending 超时视为失败。
    $stRegistry->saveMappingState(['applied' => false, 'pending' => false, 'at' => time(), 'error' => 'forced cleanup failure', 'error_code' => 'publish.apply_failed']);
    $stNoneFail = (array)$stStateMethod->invoke($stKernel, 'nonefail', [], 'none');
    check(
        ($stNoneFail['status'] ?? '') === 'error'
            && ($stNoneFail['state'] ?? '') === 'failed'
            && str_contains((string)($stNoneFail['reason'] ?? ''), 'forced cleanup failure')
            && ($stNoneFail['retryable'] ?? false) === true,
        '2026-12-25 process-only policy exposes cleanup failure instead of process_only',
        json_encode($stNoneFail, JSON_UNESCAPED_UNICODE)
    );
    $stRegistry->saveMappingState(['applied' => true, 'pending' => false, 'at' => time(), 'error' => '', 'error_code' => '']);
    $stRegistry->suppressAuto('suppch');
    $stSuppressed = (array)$stStateMethod->invoke($stKernel, 'suppch', ['urls' => ['/suppch/playlist.m3u8']], 'auto');
    $stMappingMethod = new ReflectionMethod($stKernel, 'publishMappingData');
    $stRegistry->suppressAuto('autopub');
    $stMapData = (array)$stMappingMethod->invoke($stKernel);
    check(
        ($stSuppressed['status'] ?? '') === 'unpublished'
            && ($stSuppressed['published'] ?? true) === false
            && ($stSuppressed['state'] ?? '') === 'unpublished'
            && ($stSuppressed['retryable'] ?? false) === true
            && ($stMapData['exposure']['autopub']['suppressed'] ?? false) === true
            && ($stMapData['exposure']['autopub']['urls'] ?? ['x']) === [],
        '2026-12-25 suppressed auto entry reports unpublished/retryable and exposure has no URLs',
        json_encode(['state' => $stSuppressed, 'exposure' => $stMapData['exposure']['autopub'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 抑制自动入口但同时有手动入口：exposure 必须保留手动 URL（不能整频道清空）。
    $stRegistry->saveSettings($autoRegistry->settings());
    $stAutoFailEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'autofail' && !empty($candidateEntry['auto_publish'])) {
            $stAutoFailEntry = $candidateEntry;
        }
    }
    $stManualTarget = (string)($stAutoFailEntry['target'] ?? '');
    $stRegistry->upsert([
        'id' => 'man-autofail', 'channel' => 'autofail', 'channel_id' => (string)($stAutoFailEntry['channel_id'] ?? 'autofail'),
        'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/live/autofail',
        'url' => '/live/autofail/playlist.m3u8', 'target' => $stManualTarget,
        'access' => 'public', 'allow' => [], 'deny' => [], 'status' => 'pending',
    ]);
    $stRegistry->suppressAuto('autofail');
    $stRegistry->saveMappingState(['applied' => true, 'pending' => false, 'at' => time(), 'error' => '', 'error_code' => '']);
    $stMapManual = (array)$stMappingMethod->invoke($stKernel);
    $stManualExposure = $stMapManual['exposure']['autofail'] ?? null;
    $stManualState = (array)$stStateMethod->invoke($stKernel, 'autofail', is_array($stManualExposure) ? $stManualExposure : null, 'auto');
    check(
        is_array($stManualExposure)
            && ($stManualExposure['suppressed'] ?? false) === true
            && in_array('/live/autofail/playlist.m3u8', (array)($stManualExposure['urls'] ?? []), true)
            && (($stManualExposure['outputs'][0]['urls'] ?? []) === ['/live/autofail/playlist.m3u8'])
            && (($stManualExposure['outputs'][0]['service_access']['url'] ?? '') === '/live/autofail/playlist.m3u8')
            && ($stManualState['status'] ?? '') === 'published'
            && ($stManualState['published'] ?? false) === true,
        '2026-12-25 suppressed auto entry keeps manual exposure URLs and published state',
        json_encode(['exposure' => $stManualExposure, 'state' => $stManualState], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $stRegistry->saveMappingState(['applied' => false, 'pending' => true, 'at' => time() - 200, 'error' => '', 'error_code' => '']);
    $stTimedOut = (array)$stStateMethod->invoke($stKernel, 'timeoutch', ['urls' => ['/timeoutch/playlist.m3u8']], 'auto');
    check(
        ($stTimedOut['status'] ?? '') === 'error'
            && ($stTimedOut['state'] ?? '') === 'failed'
            && str_contains((string)($stTimedOut['reason'] ?? ''), '超时')
            && ($stTimedOut['retryable'] ?? false) === true,
        '2026-12-25 stale pending finalizer state times out as failure with retry',
        json_encode($stTimedOut, JSON_UNESCAPED_UNICODE)
    );

    // G. 已发布但频道默认停用：探针 404 标未启动（disabled），不算发布失败；运行中仍 404 才算 error。
    $store->upsertChannel('probeme', 'transcode', 'd', false, 'probeme');
    $store->setDesiredState('probeme', 'off');
    $store->setObservedState('probeme', 'STOPPED');
    $probeServiceMethod = new ReflectionMethod($stKernel, 'probeService');
    $stoppedProbe = new \Streaming\Kernel\PublishProbe('http://127.0.0.1:18100', static function (string $url): array {
        return ['status' => 404, 'body' => '', 'latency_ms' => 1];
    });
    $probeEntry = [
        'id' => 'auto-probe', 'channel' => 'probeme', 'channel_id' => 'probeme', 'output' => 'hls',
        'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/probeme',
        'url' => '/probeme/playlist.m3u8', 'target' => $autoRoot . '/probeme', 'segment' => '2',
        'access' => 'intranet', 'allow' => [], 'deny' => [], 'status' => 'pending', 'auto_publish' => true,
    ];
    $probeStopped = (array)$probeServiceMethod->invoke($stKernel, $stoppedProbe, $probeEntry);
    $store->setDesiredState('probeme', 'on');
    $store->setObservedState('probeme', 'RUNNING');
    $probeRunning = (array)$probeServiceMethod->invoke($stKernel, $stoppedProbe, $probeEntry);
    check(
        ($probeStopped['status'] ?? '') === 'disabled'
            && str_contains((string)($probeStopped['note'] ?? ''), '频道未启动')
            && ($probeRunning['status'] ?? '') === 'error',
        '2026-12-25 stopped channel 404 is not counted as publish error while running channel 404 is',
        json_encode(['stopped' => $probeStopped, 'running' => $probeRunning], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // H. 非法 publish.policy 不被静默当成 auto，保存返回 422 且不落盘。
    $badPolicyRaw = $autoRaw . "#publish.policy sometimes\n";
    $badPolicySave = $autoServer->handle([
        'request_id' => 'bad-policy-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'badpolicy', 'raw' => $badPolicyRaw, 'if_digest' => ''],
    ]);
    $badPolicyLoader = null;
    try {
        (new ConfigLoader())->loadString($badPolicyRaw, 'badpolicy');
    } catch (\Throwable $e) {
        $badPolicyLoader = $e->getMessage();
    }
    check(
        ($badPolicySave['ok'] ?? true) === false
            && ($badPolicySave['code'] ?? '') === 'config.invalid'
            && ($badPolicySave['status'] ?? 0) === 422
            && !is_file($autoBase . '/tvlist/badpolicy.tvlist')
            && str_contains((string)$badPolicyLoader, 'publish.policy'),
        '2026-12-25 invalid publish.policy rejected with 422 instead of treated as auto',
        json_encode(['save' => $badPolicySave, 'loader' => $badPolicyLoader], JSON_UNESCAPED_UNICODE)
    );

    // ===== 2026-12-28：新建频道默认启用并自动启动 =====
    $asBase = $tmp . '/new-channel-autostart';
    @mkdir($asBase . '/config', 0700, true);
    @mkdir($asBase . '/tvlist', 0700, true);
    @mkdir($asBase . '/media', 0700, true);
    $asStore = \Streaming\Infrastructure\StateStore::open($asBase . '/state.sqlite');
    $asSup = new \Streaming\Kernel\Supervisor($asStore, $backend);
    $asContext = new \Streaming\Contract\RuntimeContext(
        root: $root,
        paths: [
            'root' => $root,
            'config' => $asBase . '/config',
            'encoding_params' => $root . '/config/encoding-params',
            'tvlist' => $asBase . '/tvlist',
            'media' => $asBase . '/media',
            'logs' => $asBase . '/logs',
        ],
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        storage: ['tmpfs' => ['serviceRoot' => 'svc-as', 'preferMount' => ''], 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1],
    );
    $asEngine = new \Streaming\Kernel\ReconcileEngine(
        store: $asStore,
        loader: new \Streaming\Kernel\ConfigLoader(),
        planner: $planner,
        preflight: new \Streaming\Kernel\PreflightRunner(),
        supervisor: $asSup,
        context: $asContext,
        tvlistDir: $asBase . '/tvlist',
        skipPreflight: true,
    );
    $asConfig = $controlConfig;
    $asConfig['paths']['config'] = $asBase . '/config';
    $asConfig['paths']['root'] = $asBase;
    $asConfig['paths']['tvlist'] = $asBase . '/tvlist';
    $asConfig['paths']['media'] = $asBase . '/media';
    $asConfig['paths']['logs'] = $asBase . '/logs';
    $asConfig['storage'] = ['tmpfs' => ['serviceRoot' => 'svc-as', 'preferMount' => ''], 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1];
    $asConfig['runtime']['max_spawn_per_cycle'] = 3;
    // follow 输出根显式化，便于断言输出目录使用最终 channel_id。
    @mkdir($asBase . '/media/root', 0700, true);
    (new \Streaming\Kernel\PublishRegistry($asBase . '/config/publish.json'))->saveSettings([
        'defaultPath' => '/', 'root' => $asBase . '/media/root', 'aliases' => [], 'port' => 0,
    ]);
    $asPubSync = static function (array $entries, bool $selfTest, array $publishSettings = []): array {
        return ['applied' => true, 'mode' => 'access_filter', 'groups' => count($entries), 'site' => '/tmp/fake-as.caddy', 'rules' => [], 'backup' => ''];
    };
    $asServer = new \Streaming\Control\ControlServer(
        'tcp://127.0.0.1:19993', $asStore, $asEngine, $asSup, $asContext, $asConfig, $asPubSync, null
    );
    $asRaw = "#type transcode\n#enabled true\n#publish.policy none\n#inputs.0.url rtsp://127.0.0.1/live/autostart\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
        . "#outputs.0.pathMode follow\n#outputs.0.storage.mode disk\n#storage.maxBytes 1048576\n";
    $asSave = $asServer->handle([
        'request_id' => 'autostart-new', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autostartone', 'raw' => $asRaw, 'if_digest' => ''],
    ]);
    $asRow = $asStore->getChannel('autostartone');
    $asRunning = false;
    foreach ($asStore->listTasks('autostartone') as $asTask) {
        if (in_array((string)($asTask['state'] ?? ''), ['RUNNING', 'STARTING', 'DEGRADED'], true)) {
            $asRunning = true;
        }
    }
    check(
        ($asSave['ok'] ?? false) === true
            && is_array($asRow)
            && (int)($asRow['enabled'] ?? 0) === 1
            && ($asRow['desired_state'] ?? '') === 'on'
            && ($asSave['data']['auto_start']['attempted'] ?? false) === true
            && ($asSave['data']['auto_start']['desired'] ?? '') === 'on'
            && ($asSave['data']['auto_start']['ok'] ?? false) === true
            && ($asSave['data']['auto_start']['spawned'] ?? 0) >= 1
            && in_array((string)($asSave['data']['auto_start']['observed'] ?? ''), ['RUNNING', 'STARTING', 'DEGRADED'], true)
            && $asRunning
            && is_array($asSave['data']['reconcile']['channels'] ?? null),
        '2026-12-28 new enabled channel defaults desired=on and attempts auto start',
        json_encode(['auto_start' => $asSave['data']['auto_start'] ?? null, 'row' => $asRow, 'reconcile' => $asSave['data']['reconcile'] ?? null], JSON_UNESCAPED_UNICODE)
    );
    // 删除频道后同名重建：channels 旧行 desired_state=off 也必须重新置 on 并真正拉起任务。
    $asRecreateFirst = $asServer->handle([
        'request_id' => 'autostart-recreate-first', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'recreateone', 'raw' => $asRaw, 'if_digest' => ''],
    ]);
    $asDelete = $asServer->handle([
        'request_id' => 'autostart-delete', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => 'recreateone'],
    ]);
    $asRowAfterDelete = $asStore->getChannel('recreateone');
    $asRecreate = $asServer->handle([
        'request_id' => 'autostart-recreate', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'recreateone', 'raw' => $asRaw, 'if_digest' => ''],
    ]);
    $asRecreateRow = $asStore->getChannel('recreateone');
    $asRecreateRunning = false;
    foreach ($asStore->listTasks('recreateone') as $asTask) {
        if (in_array((string)($asTask['state'] ?? ''), ['RUNNING', 'STARTING', 'DEGRADED'], true)) {
            $asRecreateRunning = true;
        }
    }
    check(
        ($asRecreateFirst['ok'] ?? false) === true
            && ($asRecreateFirst['data']['auto_start']['ok'] ?? false) === true
            && ($asDelete['ok'] ?? false) === true
            && is_array($asRowAfterDelete)
            && ($asRowAfterDelete['desired_state'] ?? '') === 'off'
            && ($asRecreate['ok'] ?? false) === true
            && ($asRecreate['data']['auto_start']['attempted'] ?? false) === true
            && ($asRecreate['data']['auto_start']['ok'] ?? false) === true
            && ($asRecreate['data']['auto_start']['desired'] ?? '') === 'on'
            && ($asRecreate['data']['auto_start']['spawned'] ?? 0) >= 1
            && is_array($asRecreateRow) && ($asRecreateRow['desired_state'] ?? '') === 'on'
            && $asRecreateRunning,
        '2026-12-28 delete then recreate same channel auto starts again',
        json_encode(['first' => $asRecreateFirst['data']['auto_start'] ?? null, 'delete' => $asDelete['ok'] ?? null, 'afterDelete' => $asRowAfterDelete, 'recreate' => $asRecreate['data']['auto_start'] ?? null, 'running' => $asRecreateRunning], JSON_UNESCAPED_UNICODE)
    );
    $asSup->stopChannel('recreateone');
    $asDisabledRaw = str_replace('#enabled true', '#enabled false', $asRaw);
    $asDisabled = $asServer->handle([
        'request_id' => 'autostart-disabled', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autostartoff', 'raw' => $asDisabledRaw, 'if_digest' => ''],
    ]);
    $asDisabledRow = $asStore->getChannel('autostartoff');
    check(
        ($asDisabled['ok'] ?? false) === true
            && ($asDisabled['data']['auto_start']['attempted'] ?? true) === false
            && ($asDisabled['data']['auto_start']['desired'] ?? '') === 'off'
            && is_array($asDisabledRow)
            && (int)($asDisabledRow['enabled'] ?? 1) === 0
            && ($asDisabledRow['desired_state'] ?? '') === 'off',
        '2026-12-28 explicitly disabled new channel is not auto started',
        json_encode(['auto_start' => $asDisabled['data']['auto_start'] ?? null, 'row' => $asDisabledRow], JSON_UNESCAPED_UNICODE)
    );
    // 管理员手工停止后编辑配置（#enabled 仍 true）不得把 desired_state 强行改回 on。
    $asStore->setDesiredState('autostartone', 'off');
    $asSup->stopChannel('autostartone');
    $asRowBefore = $asStore->getChannel('autostartone');
    $asEditRaw = str_replace("\n#inputs.0.url", "\n#description 编辑不改停止意图\n#inputs.0.url", $asRaw);
    $asEdit = $asServer->handle([
        'request_id' => 'autostart-edit-stopped', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'autostartone', 'raw' => $asEditRaw, 'if_digest' => (string)($asSave['data']['digest'] ?? '')],
    ]);
    $asRowAfter = $asStore->getChannel('autostartone');
    check(
        ($asEdit['ok'] ?? false) === true
            && ($asRowBefore['desired_state'] ?? '') === 'off'
            && is_array($asRowAfter) && ($asRowAfter['desired_state'] ?? '') === 'off'
            && ($asEdit['data']['auto_start']['attempted'] ?? true) === false,
        '2026-12-28 editing existing stopped channel preserves admin stop intent',
        json_encode(['before' => $asRowBefore, 'after' => $asRowAfter, 'auto_start' => $asEdit['data']['auto_start'] ?? null], JSON_UNESCAPED_UNICODE)
    );
    $asSup->stopChannel('autostartone');
    $asSup->stopChannel('autostartoff');
    // 新建模板/向导默认与提示文案。
    $asQuickSrc = (string)file_get_contents($root . '/src/Http/HttpKernel.php');
    $asViewSrc = (string)file_get_contents($root . '/src/Http/View.php');
    $asJsSrc = (string)file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($asQuickSrc, "\$lines = ['#type transcode', '#enabled true'];")
            && str_contains($asViewSrc, "'enabled' => 'true'")
            && str_contains($asViewSrc, '>启用（默认，创建后自动启动）</option>')
            && str_contains($asViewSrc, '创建后默认启用并自动启动')
            && str_contains($asJsSrc, '重试启动')
            && str_contains($asJsSrc, 'auto_start'),
        '2026-12-28 quick/advanced create defaults and UI reflect auto start',
        json_encode([
            'quick' => str_contains($asQuickSrc, "#enabled true"),
            'view' => str_contains($asViewSrc, '创建后默认启用并自动启动'),
            'js' => str_contains($asJsSrc, '重试启动'),
        ], JSON_UNESCAPED_UNICODE)
    );

    // follow 输出目录必须使用最终入库 channel_id：显式 ID、自动派生、同名不同 ID。
    $asFollowRaw = $asRaw;
    $asPlanExplicit = $asEngine->planRaw('explicitname', $asFollowRaw, false, 'explicitid1');
    $asPlanExplicitJson = json_encode(array_map(static fn ($p): array => $p->argv, $asPlanExplicit['plan']->processes), JSON_UNESCAPED_SLASHES);
    $asExplicitSave = $asServer->handle([
        'request_id' => 'follow-explicit-save', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'explicitname', 'raw' => $asFollowRaw, 'if_digest' => '', 'channel_id' => 'explicitid1'],
    ]);
    $asExplicitRow = $asStore->getChannel('explicitname');
    $asExplicitPlan = $asEngine->planChannel('explicitname');
    $asExplicitPlanJson = json_encode(array_map(static fn ($p): array => $p->argv, $asExplicitPlan['plan']->processes), JSON_UNESCAPED_SLASHES);
    $asPlanDerived = $asEngine->planRaw('normalid', str_replace('#enabled true', '#enabled false', $asFollowRaw), false);
    $asPlanDerivedJson = json_encode(array_map(static fn ($p): array => $p->argv, $asPlanDerived['plan']->processes), JSON_UNESCAPED_SLASHES);
    $asPlanOtherId = $asEngine->planRaw('explicitname', $asFollowRaw, false, 'explicitid2');
    $asPlanOtherIdJson = json_encode(array_map(static fn ($p): array => $p->argv, $asPlanOtherId['plan']->processes), JSON_UNESCAPED_SLASHES);
    check(
        ($asExplicitSave['ok'] ?? false) === true
            && is_array($asExplicitRow) && ($asExplicitRow['channel_id'] ?? '') === 'explicitid1'
            && str_contains($asPlanExplicitJson, $asBase . '/media/root/explicitid1')
            && !str_contains($asPlanExplicitJson, $asBase . '/media/root/explicitname')
            && str_contains($asExplicitPlanJson, $asBase . '/media/root/explicitid1')
            && !str_contains($asExplicitPlanJson, $asBase . '/media/root/explicitname')
            && str_contains($asPlanDerivedJson, $asBase . '/media/root/normalid')
            && str_contains($asPlanOtherIdJson, $asBase . '/media/root/explicitid2')
            && !str_contains($asPlanOtherIdJson, '/media/root/explicitid1'),
        '2026-12-28 follow output directory uses final channel_id (explicit/derived/other id)',
        json_encode([
            'explicit' => $asExplicitPlanJson, 'derived' => $asPlanDerivedJson,
            'otherId' => $asPlanOtherIdJson, 'row' => $asExplicitRow,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 删除按同一 channel_id 定位内存/输出清理目标；同名重建仍沿用已入库 ID，不串到旧目录。
    $asDeleteExplicit = $asServer->handle([
        'request_id' => 'follow-explicit-delete', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => 'explicitname'],
    ]);
    $asRowAfterExplicitDelete = $asStore->getChannel('explicitname');
    $asRecreateExplicit = $asServer->handle([
        'request_id' => 'follow-explicit-recreate', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'explicitname', 'raw' => $asFollowRaw, 'if_digest' => ''],
    ]);
    $asRecreatePlan = $asEngine->planChannel('explicitname');
    $asRecreatePlanJson = json_encode(array_map(static fn ($p): array => $p->argv, $asRecreatePlan['plan']->processes), JSON_UNESCAPED_SLASHES);
    check(
        ($asDeleteExplicit['ok'] ?? false) === true
            && is_array($asRowAfterExplicitDelete)
            && ($asRowAfterExplicitDelete['desired_state'] ?? '') === 'off'
            && ($asRecreateExplicit['ok'] ?? false) === true
            && ($asRecreateExplicit['data']['channel_id'] ?? '') === 'explicitid1'
            && str_contains($asRecreatePlanJson, $asBase . '/media/root/explicitid1')
            && !str_contains($asRecreatePlanJson, $asBase . '/media/root/explicitname'),
        '2026-12-28 delete/recreate follow target stays on persisted channel_id',
        json_encode(['delete' => $asDeleteExplicit['ok'] ?? null, 'recreate' => $asRecreateExplicit['data']['channel_id'] ?? null, 'plan' => $asRecreatePlanJson], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $asSup->stopChannel('explicitname');
    // ===== 2026-12-28：follow 输出未显式 storage.mode 时默认落内存盘，删除/停止清理也须按最终 channel_id =====
    $fmemLinux = DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm') && \Streaming\Infrastructure\StorageGuard::isTmpfs('/dev/shm') === true;
    $fmemBase = $tmp . '/follow-memory-delete';
    @mkdir($fmemBase . '/config', 0700, true);
    @mkdir($fmemBase . '/tvlist', 0700, true);
    @mkdir($fmemBase . '/media', 0700, true);
    @mkdir($fmemBase . '/logs', 0700, true);
    $fmemServiceRoot = 'tva-fmem-' . bin2hex(random_bytes(4));
    $fmemStorage = [
        'tmpfs' => ['serviceRoot' => $fmemServiceRoot, 'preferMount' => '/dev/shm'],
        'memorySweepSeconds' => 15,
        'memoryHotInterval' => 1,
    ];
    (new \Streaming\Kernel\PublishRegistry($fmemBase . '/config/publish.json'))->saveSettings([
        'defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 0,
    ]);
    // 关键：只有 pathMode follow，不写 outputs.0.storage.mode（生产 followid-qa 配置形态）。
    $fmemRaw = "#type transcode\n#enabled false\n#publish.policy none\n#inputs.0.url rtsp://127.0.0.1/live/followmem\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
        . "#outputs.0.pathMode follow\n#outputs.0.segment 10\n#outputs.0.list 6\n"
        . "#storage.maxBytes 1048576\n";
    $fmemUnitApp = [
        'paths' => ['config' => $fmemBase . '/config', 'media' => $fmemBase . '/media'],
        'storage' => $fmemStorage,
    ];
    $fmemParsed = (new \Streaming\Kernel\ConfigLoader())->loadString($fmemRaw, 'followunit');
    $fmemMemory = $fmemLinux
        ? \Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs($fmemUnitApp, $fmemParsed->data, 'fmemid1')
        : [];
    check(
        $fmemLinux && count($fmemMemory) === 1
            && ($fmemMemory[0]['mount'] ?? '') === '/dev/shm'
            && ($fmemMemory[0]['root'] ?? '') === '/dev/shm/' . $fmemServiceRoot . '/fmemid1'
            && ($fmemMemory[0]['legacy'] ?? true) === false,
        '2026-12-28 follow output without storage.mode resolves to memory root by channel_id',
        json_encode($fmemMemory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // 按解析出的实际根清理：只删目标频道目录，邻居目录保留；停止清空保留目录本身。
    $fmemFakeMount = $fmemBase . '/fake-mount';
    $fmemFakeService = $fmemFakeMount . '/svc';
    $fmemFakeTarget = $fmemFakeService . '/memroot1';
    $fmemFakeClear = $fmemFakeService . '/memclear1';
    $fmemFakeNeighbor = $fmemFakeService . '/neighbor1';
    @mkdir($fmemFakeTarget, 0700, true);
    @mkdir($fmemFakeClear, 0700, true);
    @mkdir($fmemFakeNeighbor, 0700, true);
    file_put_contents($fmemFakeTarget . '/seg.ts', 'x');
    file_put_contents($fmemFakeClear . '/seg.ts', 'x');
    file_put_contents($fmemFakeNeighbor . '/keep.ts', 'keep');
    $fmemFakeApp = ['storage' => ['tmpfs' => ['serviceRoot' => 'svc', 'preferMount' => '']]];
    $fmemRemove = \Streaming\Infrastructure\TmpfsManager::removeChannelDir($fmemFakeApp, $fmemFakeMount, 'memroot1', $fmemFakeTarget);
    $fmemClear = \Streaming\Infrastructure\TmpfsManager::clearChannelDir($fmemFakeApp, $fmemFakeMount, 'memclear1', $fmemFakeClear);
    check(
        ($fmemRemove['ok'] ?? false) === true && !is_dir($fmemFakeTarget)
            && ($fmemClear['ok'] ?? false) === true && is_dir($fmemFakeClear) && !is_file($fmemFakeClear . '/seg.ts')
            && is_file($fmemFakeNeighbor . '/keep.ts'),
        '2026-12-28 memory output cleanup honors resolved root and protects neighbor directories',
        json_encode(['remove' => $fmemRemove, 'clear' => $fmemClear], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $fmemProbe = '/dev/shm/tva-fmem-probe-' . bin2hex(random_bytes(4));
    $fmemWritable = $fmemLinux && @mkdir($fmemProbe, 0700, true);
    if ($fmemWritable) {
        @rmdir($fmemProbe);
    }
    if ($fmemWritable) {
        $fmemStore = \Streaming\Infrastructure\StateStore::open($fmemBase . '/state.sqlite');
        $fmemSup = new \Streaming\Kernel\Supervisor($fmemStore, $backend);
        $fmemPaths = [
            'root' => $root,
            'config' => $fmemBase . '/config',
            'encoding_params' => $root . '/config/encoding-params',
            'tvlist' => $fmemBase . '/tvlist',
            'media' => $fmemBase . '/media',
            'logs' => $fmemBase . '/logs',
        ];
        $fmemContext = new \Streaming\Contract\RuntimeContext(
            root: $root,
            paths: $fmemPaths,
            ffmpeg: PHP_BINARY,
            ffprobe: PHP_BINARY,
            capabilities: null,
            storage: $fmemStorage,
        );
        $fmemEngine = new \Streaming\Kernel\ReconcileEngine(
            store: $fmemStore,
            loader: new \Streaming\Kernel\ConfigLoader(),
            planner: $planner,
            preflight: new \Streaming\Kernel\PreflightRunner(),
            supervisor: $fmemSup,
            context: $fmemContext,
            tvlistDir: $fmemBase . '/tvlist',
            skipPreflight: true,
        );
        $fmemConfig = $controlConfig;
        $fmemConfig['paths']['config'] = $fmemBase . '/config';
        $fmemConfig['paths']['root'] = $fmemBase;
        $fmemConfig['paths']['tvlist'] = $fmemBase . '/tvlist';
        $fmemConfig['paths']['media'] = $fmemBase . '/media';
        $fmemConfig['paths']['logs'] = $fmemBase . '/logs';
        $fmemConfig['storage'] = $fmemStorage;
        $fmemConfig['runtime']['max_spawn_per_cycle'] = 3;
        $fmemServer = new \Streaming\Control\ControlServer(
            'tcp://127.0.0.1:19994', $fmemStore, $fmemEngine, $fmemSup, $fmemContext, $fmemConfig,
            static function (array $entries, bool $selfTest): array {
                return ['applied' => true, 'mode' => 'access_filter', 'groups' => count($entries), 'site' => '/tmp/fake-fmem.caddy', 'rules' => [], 'backup' => ''];
            },
            null
        );
        $fmemExplicitDir = '/dev/shm/' . $fmemServiceRoot . '/fmemid1';
        $fmemNeighbor = '/dev/shm/' . $fmemServiceRoot . '/neighbor1';
        @mkdir($fmemNeighbor, 0700, true);
        file_put_contents($fmemNeighbor . '/keep.ts', 'neighbor');

        $fmemExplicitSave = $fmemServer->handle([
            'request_id' => 'fmem-explicit-save', 'actor' => 'test', 'action' => 'config.save',
            'payload' => ['channel' => 'fmem-chan', 'raw' => $fmemRaw, 'if_digest' => '', 'channel_id' => 'fmemid1'],
        ]);
        $fmemExplicitRow = $fmemStore->getChannel('fmem-chan');
        $fmemDerivedSave = $fmemServer->handle([
            'request_id' => 'fmem-derived-save', 'actor' => 'test', 'action' => 'config.save',
            'payload' => ['channel' => 'followautoderived', 'raw' => $fmemRaw, 'if_digest' => ''],
        ]);
        $fmemDerivedRow = $fmemStore->getChannel('followautoderived');
        $fmemDerivedId = (string)($fmemDerivedRow['channel_id'] ?? '');
        $fmemDerivedDir = $fmemDerivedId !== '' ? '/dev/shm/' . $fmemServiceRoot . '/' . $fmemDerivedId : '';
        if (is_dir($fmemExplicitDir)) {
            file_put_contents($fmemExplicitDir . '/old.ts', 'old');
        }
        $fmemPreDir = is_dir($fmemExplicitDir);
        $fmemPreMarker = is_file($fmemExplicitDir . '/old.ts');
        $fmemDelete = $fmemServer->handle([
            'request_id' => 'fmem-explicit-delete', 'actor' => 'test', 'action' => 'config.delete',
            'payload' => ['channel' => 'fmem-chan'],
        ]);
        $fmemRowAfterDelete = $fmemStore->getChannel('fmem-chan');
        check(
            ($fmemExplicitSave['ok'] ?? false) === true
                && is_array($fmemExplicitRow) && ($fmemExplicitRow['channel_id'] ?? '') === 'fmemid1'
                && ($fmemExplicitSave['data']['channel_id'] ?? '') === 'fmemid1'
                && ($fmemDerivedSave['ok'] ?? false) === true
                && $fmemDerivedId !== '' && $fmemDerivedId !== 'followautoderived'
                && $fmemDerivedDir !== '' && is_dir($fmemDerivedDir)
                && $fmemPreDir && $fmemPreMarker
                && ($fmemDelete['ok'] ?? false) === true
                && is_array($fmemRowAfterDelete) && ($fmemRowAfterDelete['desired_state'] ?? '') === 'off'
                && !is_dir($fmemExplicitDir)
                && is_dir($fmemDerivedDir)
                && is_file($fmemNeighbor . '/keep.ts'),
            '2026-12-28 delete cleans follow memory output for explicit channel_id without touching neighbors',
            json_encode([
                'explicitSave' => $fmemExplicitSave['data']['channel_id'] ?? null,
                'delete' => $fmemDelete['ok'] ?? null,
                'explicitGone' => !is_dir($fmemExplicitDir),
                'preDir' => $fmemPreDir, 'preMarker' => $fmemPreMarker,
                'rowDesired' => $fmemRowAfterDelete['desired_state'] ?? null, 'rowId' => $fmemExplicitRow['channel_id'] ?? null, 'explicitOk' => $fmemExplicitSave['ok'] ?? null,
                'saveId' => $fmemExplicitSave['data']['channel_id'] ?? null,
                'derivedId' => $fmemDerivedId, 'derivedSaveOk' => $fmemDerivedSave['ok'] ?? null,
                'derivedDir' => $fmemDerivedDir, 'derivedKept' => is_dir($fmemDerivedDir),
                'neighborKept' => is_file($fmemNeighbor . '/keep.ts'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        // 同名重建沿用已入库 ID；新目录独立重建（不带旧文件），再次删除同样清理；派生 ID 频道删除也清理。
        $fmemRecreate = $fmemServer->handle([
            'request_id' => 'fmem-recreate-save', 'actor' => 'test', 'action' => 'config.save',
            'payload' => ['channel' => 'fmem-chan', 'raw' => $fmemRaw, 'if_digest' => ''],
        ]);
        $fmemRecreateDir = is_dir($fmemExplicitDir);
        $fmemRecreateClean = is_dir($fmemExplicitDir) && !is_file($fmemExplicitDir . '/old.ts');
        $fmemDelete2 = $fmemServer->handle([
            'request_id' => 'fmem-recreate-delete', 'actor' => 'test', 'action' => 'config.delete',
            'payload' => ['channel' => 'fmem-chan'],
        ]);
        $fmemDerivedDelete = $fmemServer->handle([
            'request_id' => 'fmem-derived-delete', 'actor' => 'test', 'action' => 'config.delete',
            'payload' => ['channel' => 'followautoderived'],
        ]);
        check(
            ($fmemRecreate['ok'] ?? false) === true
                && ($fmemRecreate['data']['channel_id'] ?? '') === 'fmemid1'
                && $fmemRecreateDir && $fmemRecreateClean
                && ($fmemDelete2['ok'] ?? false) === true && !is_dir($fmemExplicitDir)
                && ($fmemDerivedDelete['ok'] ?? false) === true && $fmemDerivedDir !== '' && !is_dir($fmemDerivedDir)
                && is_file($fmemNeighbor . '/keep.ts'),
            '2026-12-28 recreate/delete follow memory directories stay isolated per final channel_id',
            json_encode([
                'recreateId' => $fmemRecreate['data']['channel_id'] ?? null,
                'oldFileAbsent' => $fmemRecreateClean,
                'explicitGone' => !is_dir($fmemExplicitDir),
                'derivedGone' => !is_dir($fmemDerivedDir),
                'neighborKept' => is_file($fmemNeighbor . '/keep.ts'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        // 清理测试夹具（仅本用例的 serviceRoot 与邻居目录）。
        @unlink($fmemNeighbor . '/keep.ts');
        @rmdir($fmemNeighbor);
        @rmdir('/dev/shm/' . $fmemServiceRoot);
    } else {
        check(true, '2026-12-28 follow memory delete integration skipped: /dev/shm not writable in this environment');
    }
    // ===== 2026-12-28 新口径：固定 18100/18443、无证书管理/独立流端口、流与管理 ACL、默认发布静态根 =====
    $paApp = [
        'paths' => [
            'root' => $tmp . '/pa-app',
            'config' => $tmp . '/pa-app/config',
            'media' => $tmp . '/pa-app/media',
            'tvlist' => $tmp . '/pa-app/tvlist',
            'state' => $tmp . '/pa-app/var/state/transcoder.sqlite',
        ],
        'publish' => ['port' => 18100],
        'storage' => [],
    ];
    $paDefault = \Streaming\Kernel\PublishSettings::resolve([]);
    $paLegacy = \Streaming\Kernel\PublishSettings::resolve(['protocol' => 'redirect', 'port' => 18101, 'tls' => ['mode' => 'acme']]);
    $paAccess = \Streaming\Kernel\PublishSettings::validate([
        'protocol' => 'https',
        'access' => [
            'stream' => ['allow' => '10.0.0.0/8, 192.168.1.0/24', 'deny' => ['203.0.113.7']],
            'admin' => ['allow' => [], 'deny' => ['198.51.100.0/24']],
        ],
    ], $paApp);
    check(
        ($paDefault['protocol'] ?? '') === 'both'
            && ($paDefault['access']['stream']['allow'] ?? null) === []
            && ($paDefault['access']['admin']['deny'] ?? null) === []
            && !array_key_exists('tls', $paDefault) && !array_key_exists('port', $paDefault)
            && ($paLegacy['protocol'] ?? '') === 'https'
            && !array_key_exists('tls', $paLegacy) && !array_key_exists('port', $paLegacy)
            && ($paAccess['protocol'] ?? '') === 'https'
            && ($paAccess['access']['stream']['allow'] ?? []) === ['10.0.0.0/8', '192.168.1.0/24']
            && ($paAccess['access']['admin']['deny'] ?? []) === ['198.51.100.0/24'],
        '2026-12-28 publish defaults both/http/https ACL and legacy tls/port removed',
        json_encode(['default' => $paDefault, 'legacy' => $paLegacy, 'access' => $paAccess], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    $paErrCode = static function (callable $fn): string {
        try {
            $fn();
            return '';
        } catch (\Streaming\Kernel\PublishTlsException $e) {
            return $e->errorCode;
        } catch (\Throwable $e) {
            return 'other:' . $e->getMessage();
        }
    };
    $paProtocols = [];
    foreach (['both', 'http', 'https'] as $pv) {
        $paProtocols[$pv] = \Streaming\Kernel\PublishSettings::validate(['protocol' => $pv], $paApp)['protocol'] ?? '';
    }
    $paBadProtocol = $paErrCode(static fn () => \Streaming\Kernel\PublishSettings::validate(['protocol' => ['both']], $paApp));
    $paBadAccess = $paErrCode(static fn () => \Streaming\Kernel\PublishSettings::validate(['access' => ['admin' => ['deny' => ['not-an-ip']]]], $paApp));
    $paBadNested = $paErrCode(static fn () => \Streaming\Kernel\PublishSettings::validate(['access' => ['admin' => ['allow' => [['x']]]]], $paApp));
    check(
        $paProtocols === ['both' => 'both', 'http' => 'http', 'https' => 'https']
            && $paBadProtocol === 'publish.protocol.invalid'
            && $paBadAccess === 'publish.access.invalid'
            && $paBadNested === 'publish.access.invalid',
        '2026-12-28 protocol and access validation accepts new values and rejects malformed input',
        json_encode(['protocols' => $paProtocols, 'errors' => [$paBadProtocol, $paBadAccess, $paBadNested]], JSON_UNESCAPED_UNICODE)
    );

    // 默认自签证书（仅内部文件，不再由服务访问设置管理；管理员可替换）。
    @mkdir($paApp['paths']['root'] . '/public', 0700, true);
    $paCert = \Streaming\Kernel\PublishTls::ensureInternalCertificate($paApp);
    $paCert2 = \Streaming\Kernel\PublishTls::ensureInternalCertificate($paApp);
    $paCertParse = ($paCert['ok'] ?? false) ? @openssl_x509_parse((string)@file_get_contents($paCert['cert'])) : false;
    $paCertSan = is_array($paCertParse) ? (string)($paCertParse['extensions']['subjectAltName'] ?? '') : '';
    check(
        ($paCert['ok'] ?? false) === true && ($paCert['generated'] ?? false) === true
            && ($paCert2['ok'] ?? false) === true && ($paCert2['generated'] ?? true) === false
            && (@fileperms((string)$paCert['cert']) & 0777) === 0644
            && (@fileperms((string)$paCert['key']) & 0777) === 0600
            && str_contains($paCertSan, 'localhost') && str_contains($paCertSan, '127.0.0.1'),
        '2026-12-28 default local self-signed certificate generated/reused with safe permissions',
        json_encode(['cert' => $paCert, 'secondGenerated' => $paCert2['generated'] ?? null, 'san' => $paCertSan], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // 默认发布静态根：public 默认入口 -> 视图链接；intranet/custom 例外保留在受管片段。
    $paRoot = $paApp['paths']['root'];
    foreach (['pubid1', 'pubid2', 'intraid1', 'custom1'] as $paId) {
        @mkdir($paRoot . '/media/hls/' . $paId, 0700, true);
        file_put_contents($paRoot . '/media/hls/' . $paId . '/playlist.m3u8', "#EXTM3U\n# {$paId}\n");
    }
    $paSettings = \Streaming\Kernel\PublishSettings::resolve(['protocol' => 'both']);
    $paSettings['_tls_cert'] = $paCert['cert'];
    $paSettings['_tls_key'] = $paCert['key'];
    $paEntry = static fn (string $id, string $access, string $path, array $extra = []): array => array_merge([
        'id' => 'map-' . $id, 'channel' => $id, 'channel_id' => $id, 'output' => 'hls', 'kind' => 'HLS',
        'mode' => 'frampp-subpath', 'path' => $path, 'target' => $paRoot . '/media/hls/' . $id,
        'url' => $path . '/playlist.m3u8', 'access' => $access, 'allow' => [], 'deny' => [], 'mapping' => true,
        'auto_publish' => true,
    ], $extra);
    $paEntries = [
        $paEntry('pubid1', 'public', '/pubid1'),
        $paEntry('intraid1', 'intranet', '/intraid1'),
        $paEntry('custom1', 'custom', '/custom1', ['allow' => ['10.0.0.0/8']]),
    ];
    $paPlan = \Streaming\Kernel\PublishStaticViews::plan($paApp, $paSettings, $paEntries);
    $paApply = \Streaming\Kernel\PublishStaticViews::apply($paPlan);
    $paViewRoot = \Streaming\Kernel\PublishStaticViews::viewRoot($paApp);
    $paLink = $paViewRoot . '/pubid1';
    $paLinkAfterFirst = is_link($paLink);
    $paLinkTarget = $paLinkAfterFirst ? (string)readlink($paLink) : '';
    $paSite = $tmp . '/pa-site.caddy';
    file_put_contents($paSite, "http://:18093 {\n\troot * {$paRoot}/public\n\troute {\n\t\trespond \"APP\" 200\n\t}\n}\n");
    $paFrag = new \Streaming\Kernel\PublishFragment($paSite, $tmp . '/pa-rules');
    $paRender = $paFrag->render($paPlan['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paSettings, $paViewRoot);
    $paHash1 = hash('sha256', $paRender['content']);
    $paEntries2 = array_merge($paEntries, [$paEntry('pubid2', 'public', '/pubid2')]);
    $paPlan2 = \Streaming\Kernel\PublishStaticViews::plan($paApp, $paSettings, $paEntries2);
    $paRender2 = $paFrag->render($paPlan2['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paSettings, $paViewRoot);
    \Streaming\Kernel\PublishStaticViews::apply($paPlan2);
    $paLinkAfterSecond = is_link($paViewRoot . '/pubid2');
    $paEntries3 = array_values(array_filter($paEntries2, static fn ($e) => $e['channel_id'] !== 'pubid1'));
    $paPlan3 = \Streaming\Kernel\PublishStaticViews::plan($paApp, $paSettings, $paEntries3);
    \Streaming\Kernel\PublishStaticViews::apply($paPlan3);
    $paRender3 = $paFrag->render($paPlan3['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paSettings, $paViewRoot);
    $paLinkAfterThird = is_link($paLink);
    check(
        array_keys($paPlan['views']) === ['pubid1']
            && array_column($paPlan['exceptions'], 'channel_id') === ['intraid1', 'custom1']
            && $paLinkAfterFirst && $paLinkTarget === $paRoot . '/media/hls/pubid1'
            && $paLinkAfterSecond
            && !$paLinkAfterThird
            && $paHash1 === hash('sha256', $paRender2['content'])
            && $paHash1 === hash('sha256', $paRender3['content'])
            && ($paApply['total'] ?? 0) === 1,
        '2026-12-28 static default views add/remove links without changing Caddy fragment',
        json_encode(['views' => array_keys($paPlan['views']), 'exceptions' => array_column($paPlan['exceptions'], 'channel_id'), 'link' => is_link($paLink), 'hashSame' => $paHash1 === hash('sha256', $paRender2['content'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // 2026-12-28（QA）：静态视图只接收 auto_publish=true 且明确 public 的自动入口；
    // 手动 public 与 access=inherit 保留为例外，避免语义不一致/放宽。
    $paManualPublic = $paEntry('manualpub', 'public', '/manualpub', ['auto_publish' => false]);
    $paInheritEntry = $paEntry('inherit1', 'inherit', '/inherit1');
    $paOnlyAutoPublic = \Streaming\Kernel\PublishStaticViews::plan($paApp, $paSettings, [
        $paEntry('autopub3', 'public', '/autopub3'),
        $paManualPublic,
        $paInheritEntry,
    ]);
    $paOnlyAutoIds = array_keys($paOnlyAutoPublic['views']);
    $paOnlyAutoExceptions = array_column($paOnlyAutoPublic['exceptions'], 'channel_id');
    check(
        $paOnlyAutoIds === ['autopub3']
            && in_array('manualpub', $paOnlyAutoExceptions, true)
            && in_array('inherit1', $paOnlyAutoExceptions, true),
        '2026-12-28 static views accept only auto public entries (manual public and inherit stay exceptions)',
        json_encode(['views' => $paOnlyAutoIds, 'exceptions' => $paOnlyAutoExceptions], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // 2026-12-28（QA）：站点片段缺少 `root *` 时回退全部入口到例外映射，不能先把频道从例外移除导致无处服务。
    $paNoRootSite = $tmp . '/pa-site-noroot.caddy';
    file_put_contents($paNoRootSite, "http://:18093 {\n\troute {\n\t\trespond 404\n\t}\n}\n");
    $paNoRootPlan = \Streaming\Kernel\PublishStaticViews::plan($paApp, $paSettings, $paEntries, $paNoRootSite);
    check(
        array_keys($paNoRootPlan['views']) === []
            && count($paNoRootPlan['exceptions']) === count($paEntries)
            && ($paNoRootPlan['view_root'] ?? 'x') === ''
            && \Streaming\Kernel\PublishStaticViews::siteSupportsStatic($paNoRootSite) === false
            && \Streaming\Kernel\PublishStaticViews::siteSupportsStatic($paSite) === true,
        '2026-12-28 static views fall back to exception mappings when site fragment lacks root line',
        json_encode(['views' => $paNoRootPlan['views'], 'exceptions' => count($paNoRootPlan['exceptions']), 'root' => $paNoRootPlan['view_root'] ?? null], JSON_UNESCAPED_UNICODE)
    );

    // 2026-12-28（QA）：应用路由前缀加入 RESERVED_SEGMENTS，避免 defaultPath/别名与其冲突导致静态视图 404。
    $paReservedResults = [];
    foreach (['channels', 'system', 'monitor', 'profiles', 'services', 'plugins', 'login', 'logout', 'signin', 'account', 'admin', 'api', 'assets', 'legacy'] as $paReservedSeg) {
        try {
            \Streaming\Kernel\PublishSettings::validate(['defaultPath' => '/' . $paReservedSeg], $paApp);
            $paReservedResults[$paReservedSeg] = 'accepted';
        } catch (\InvalidArgumentException $e) {
            $paReservedResults[$paReservedSeg] = str_contains($e->getMessage(), '不能使用应用保留名') ? 'rejected' : 'other';
        }
    }
    $paLivePrefix = \Streaming\Kernel\PublishSettings::validate(['defaultPath' => '/live'], $paApp)['defaultPath'] ?? '';
    check(
        count(array_filter($paReservedResults, static fn ($v): bool => $v === 'rejected')) === 14
            && $paLivePrefix === '/live',
        '2026-12-28 reserved app route prefixes rejected for defaultPath/aliases while /live remains allowed',
        json_encode(['results' => $paReservedResults, 'live' => $paLivePrefix], JSON_UNESCAPED_UNICODE)
    );

    // 默认流程：简单新建频道自动映射默认 public（空 allow=全部允许），policy none/手动抑制不进入映射。
    $paSimpleData = ['publish' => ['policy' => 'auto'], 'outputs' => [['name' => 'hls', 'type' => 'hls', 'pathMode' => 'custom', 'path' => $paRoot . '/media/hls/pubid1']]];
    $paSimpleMap = \Streaming\Kernel\PublishMapping::mappingEntries($paApp, $paSettings, [['channel' => 'simplech', 'channel_id' => 'simpleid1', 'data' => $paSimpleData]], [], []);
    $paNoneData = $paSimpleData; $paNoneData['publish']['policy'] = 'none';
    $paNoneMap = \Streaming\Kernel\PublishMapping::mappingEntries($paApp, $paSettings, [['channel' => 'simplech', 'channel_id' => 'simpleid1', 'data' => $paNoneData]], [], []);
    $paSuppMap = \Streaming\Kernel\PublishMapping::mappingEntries($paApp, $paSettings, [['channel' => 'simplech', 'channel_id' => 'simpleid1', 'data' => $paSimpleData]], [], ['simplech' => true]);
    $paSimplePlan = \Streaming\Kernel\PublishStaticViews::plan($paApp, $paSettings, $paSimpleMap);
    check(
        count($paSimpleMap) === 1
            && ($paSimpleMap[0]['access'] ?? '') === 'public'
            && ($paSimpleMap[0]['auto_publish'] ?? false) === true
            && ($paSimpleMap[0]['allow'] ?? null) === [] && ($paSimpleMap[0]['deny'] ?? null) === []
            && count($paNoneMap) === 0 && count($paSuppMap) === 0
            && array_keys($paSimplePlan['views']) === ['simpleid1'],
        '2026-12-28 default simple channel public auto mapping and none/suppressed excluded',
        json_encode(['map' => $paSimpleMap, 'none' => count($paNoneMap), 'supp' => count($paSuppMap), 'views' => array_keys($paSimplePlan['views'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // 协议与 ACL 渲染 + 18443 同站点（管理面/流/静态根完整克隆）。
    $paProtocolHttps = \Streaming\Kernel\PublishSettings::resolve(['protocol' => 'https']);
    $paProtocolHttps['_tls_cert'] = $paCert['cert'];
    $paProtocolHttps['_tls_key'] = $paCert['key'];
    $paHttpsRender = $paFrag->render($paPlan['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paProtocolHttps, $paViewRoot);
    $paProtocolHttp = \Streaming\Kernel\PublishSettings::resolve(['protocol' => 'http']);
    $paProtocolHttp['_tls_cert'] = $paCert['cert'];
    $paProtocolHttp['_tls_key'] = $paCert['key'];
    $paHttpOnlyRender = $paFrag->render($paPlan['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paProtocolHttp, $paViewRoot);
    $paAclCfg = \Streaming\Kernel\PublishSettings::resolve([
        'protocol' => 'both',
        'access' => [
            'stream' => ['allow' => ['10.0.0.0/8'], 'deny' => ['10.1.2.0/24']],
            'admin' => ['allow' => [], 'deny' => ['203.0.113.0/24']],
        ],
    ]);
    $paAclCfg['_tls_cert'] = $paCert['cert'];
    $paAclCfg['_tls_key'] = $paCert['key'];
    $paAclRender = $paFrag->render($paPlan['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paAclCfg, $paViewRoot);
    $paRuleText = '';
    foreach ($paAclRender['rules'] as $rpath => $rbody) {
        $paRuleText .= $rbody;
    }
    $paTlsPart = '';
    if (($tlsPos = strpos($paHttpsRender['content'], '# BEGIN tva-publish-tls')) !== false) {
        $paTlsPart = substr($paHttpsRender['content'], $tlsPos);
    }
    check(
        str_contains($paHttpsRender['content'], 'redir @tva_proto_http https://{host}:18443{uri} 308')
            && str_contains($paHttpsRender['content'], 'redir @tva_static_files https://{host}:18443{uri} 308')
            && str_contains($paHttpsRender['content'], 'https://:18443 {')
            && str_contains($paHttpsRender['content'], 'tls ' . $paCert['cert'] . ' ' . $paCert['key'])
            && str_contains($paHttpsRender['content'], 'respond "APP" 200')
            && str_contains($paTlsPart, 'respond "APP" 200')
            && !str_contains($paTlsPart, 'redir @tva_static_tls_files')
            && str_contains($paHttpOnlyRender['content'], 'respond @tva_proto_https 403')
            && str_contains($paHttpOnlyRender['content'], 'respond @tva_static_tls_files 403')
            && str_contains($paAclRender['content'], '@tva_acl_admin_deny')
            && str_contains($paAclRender['content'], '@tva_acl_stream_notallow')
            && str_contains($paAclRender['content'], 'remote_ip 203.0.113.0/24')
            && str_contains($paAclRender['content'], 'remote_ip 10.1.2.0/24')
            && str_contains($paAclRender['content'], 'not remote_ip 127.0.0.0/8 ::1/128')
            && str_contains($paAclRender['content'], 'not path /api/v1/health /api/v1/health/* /admin/api/v1/health /admin/api/v1/health/*')
            && str_contains($paAclRender['content'], 'path_regexp ^/[a-z0-9]+(/|$)')
            && str_contains($paAclRender['content'], 'not path /admin /admin/* /api /api/*')
            && !str_contains($paAclRender['content'], 'not path /admin* /api*'),
        '2026-12-28 protocol http/https and stream/admin ACL rendered for both sites',
        json_encode(['httpsHasApp' => str_contains($paTlsPart, 'respond "APP" 200'), 'acl' => substr($paRuleText, 0, 400)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // 2026-12-28（QA）：例外入口访问控制/deny 必须早于协议跳转（403 优先，不先 308）；HTTPS 克隆同样保持顺序。
    $paAclHttps = $paAclCfg;
    $paAclHttps['protocol'] = 'https';
    $paAclHttpsRender = $paFrag->render($paPlan['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paAclHttps, $paViewRoot);
    $paOrderContent = $paAclHttpsRender['content'];
    $paOrderStream = strpos($paOrderContent, '@tva_acl_stream_deny');
    $paOrderAccess = strpos($paOrderContent, 'route @tvaacc_');
    $paOrderProto = strpos($paOrderContent, '@tva_proto_http');
    $paHttpTlsPos = strpos($paHttpOnlyRender['content'], '# BEGIN tva-publish-tls');
    $paHttpTlsPart = $paHttpTlsPos === false ? '' : substr($paHttpOnlyRender['content'], $paHttpTlsPos);
    $paHttpTlsAccess = strpos($paHttpTlsPart, 'route @tvaacc_tls_');
    $paHttpTlsProto = strpos($paHttpTlsPart, '@tva_proto_https');
    check(
        $paOrderStream !== false && $paOrderAccess !== false && $paOrderProto !== false
            && $paOrderStream < $paOrderAccess && $paOrderAccess < $paOrderProto
            && $paHttpTlsAccess !== false && $paHttpTlsProto !== false && $paHttpTlsAccess < $paHttpTlsProto,
        '2026-12-28 exception ACL/deny runs before protocol redirect on HTTP and HTTPS clone',
        json_encode(['stream' => $paOrderStream, 'access' => $paOrderAccess, 'proto' => $paOrderProto, 'httpsAccess' => $paHttpTlsAccess, 'httpsProto' => $paHttpTlsProto], JSON_UNESCAPED_UNICODE)
    );

    // 2026-12-28（QA）：清空管理/流 ACL 或退出静态视图时，旧受管区块必须被移除，不能继续生效。
    $paClearSite = $tmp . '/pa-site-clear-regions.caddy';
    file_put_contents($paClearSite, $paAclRender['content']);
    $paClearFrag = new \Streaming\Kernel\PublishFragment($paClearSite, $tmp . '/pa-rules-clear');
    $paCleared = \Streaming\Kernel\PublishSettings::resolve(['protocol' => 'both']);
    $paCleared['_tls_cert'] = $paCert['cert'];
    $paCleared['_tls_key'] = $paCert['key'];
    $paClearRender = $paClearFrag->render($paEntries, \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paCleared, null);
    check(
        !str_contains($paClearRender['content'], '# BEGIN tva-publish-admin-acl')
            && !str_contains($paClearRender['content'], '# BEGIN tva-publish-stream-acl')
            && !str_contains($paClearRender['content'], '# BEGIN tva-publish-static')
            && str_contains($paClearRender['content'], '# BEGIN tva-publish-tls')
            && str_contains($paClearRender['content'], 'handle_path /pubid1/*'),
        '2026-12-28 clearing admin/stream ACL or leaving static views removes old managed regions',
        json_encode(['admin' => str_contains($paClearRender['content'], 'tva-publish-admin-acl'), 'stream' => str_contains($paClearRender['content'], 'tva-publish-stream-acl'), 'static' => str_contains($paClearRender['content'], 'tva-publish-static'), 'pubidPath' => str_contains($paClearRender['content'], 'handle_path /pubid1/*')], JSON_UNESCAPED_UNICODE)
    );

    $paDenyAllCfg = \Streaming\Kernel\PublishSettings::resolve(['protocol' => 'both', 'access' => ['stream' => ['allow' => [], 'deny' => ['0.0.0.0/0']]]]);
    $paDenyAllCfg['_tls_cert'] = $paCert['cert']; $paDenyAllCfg['_tls_key'] = $paCert['key'];
    $paDenyAllRender = $paFrag->render($paPlan['exceptions'], \Streaming\Kernel\PublishFragment::MODE_ACCESS_FILTER, $paDenyAllCfg, $paViewRoot);
    check(
        str_contains($paDenyAllRender['content'], '@tva_static_files_deny')
            && str_contains($paDenyAllRender['content'], 'remote_ip 0.0.0.0/0')
            && str_contains($paDenyAllRender['content'], 'not remote_ip 127.0.0.0/8 ::1/128'),
        '2026-12-28 deny 0.0.0.0/0 keeps rule and exempts loopback via not remote_ip',
        json_encode(['hasDeny' => str_contains($paDenyAllRender['content'], 'remote_ip 0.0.0.0/0')], JSON_UNESCAPED_UNICODE)
    );

    // 服务访问页与 API：无证书管理/独立流端口，显示 ACL/静态 mapping。
    $paUi = \Streaming\Http\View::services([
        'services' => [], 'channels' => [],
        'publishSettings' => [
            'settings' => $paAclCfg + ['protocol' => 'both'],
            'static' => ['enabled' => true, 'count' => 1, 'exceptions' => 2, 'policy' => 'public'],
            'digest' => 'd', 'hasSettings' => true, 'published' => true, 'exposure' => [], 'tmpfs' => [],
        ],
    ], ['caps' => []]);
    $paCheckResp = $cServer->handle(['request_id' => 'req-pa-check', 'actor' => 'test', 'action' => 'publish.settings', 'payload' => []]);
    $paBadSaveAccess = $cServer->handle([
        'request_id' => 'req-pa-bad-access', 'actor' => 'test', 'action' => 'publish.settings.save',
        'payload' => [
            'defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'protocol' => 'both',
            'access' => ['admin' => ['deny' => ['bad-ip']]],
            'if_digest' => (string)($paCheckResp['data']['digest'] ?? ''),
        ],
    ]);
    check(
        str_contains($paUi, 'id="publish-access-card"')
            && str_contains($paUi, 'id="pub-access-stream-allow"')
            && str_contains($paUi, 'id="pub-access-admin-deny"')
            && !str_contains($paUi, 'publish-tls-card')
            && !str_contains($paUi, 'id="pub-port"')
            && str_contains($paUi, 'id="pub-static-views"')
            && ($paCheckResp['ok'] ?? false) === true
            && !array_key_exists('tls', (array)($paCheckResp['data']['settings'] ?? []))
            && !array_key_exists('port', (array)($paCheckResp['data']['settings'] ?? []))
            && ($paBadSaveAccess['ok'] ?? true) === false
            && ($paBadSaveAccess['code'] ?? '') === 'publish.access.invalid'
            && ($paBadSaveAccess['status'] ?? 0) === 422,
        '2026-12-28 services UI/API expose ACL+protocol and remove certificate/port management',
        json_encode(['badSave' => ['code' => $paBadSaveAccess['code'] ?? null, 'status' => $paBadSaveAccess['status'] ?? null]], JSON_UNESCAPED_UNICODE)
    );

    // 2026-12-29：服务访问拆为 4 标签（默认发布入口），面板一一对应；无 JS 时全部面板仍可读。
    $paTabKeys = ['entries', 'paths', 'access', 'test'];
    $paTabCount = substr_count($paUi, 'data-services-tab="');
    $paPanelCount = substr_count($paUi, 'data-services-panel="');
    $paPanelPos = [];
    foreach ($paTabKeys as $paTabKey) {
        $paPanelPos[$paTabKey] = strpos($paUi, 'id="svc-panel-' . $paTabKey . '"');
    }
    $paTabSlices = [];
    foreach ($paTabKeys as $paIdx => $paTabKey) {
        $paStart = $paPanelPos[$paTabKey];
        $paEnd = $paIdx + 1 < count($paTabKeys) ? $paPanelPos[$paTabKeys[$paIdx + 1]] : strlen($paUi);
        $paTabSlices[$paTabKey] = ($paStart === false || $paEnd === false) ? '' : substr($paUi, (int)$paStart, (int)$paEnd - (int)$paStart);
    }
    check(
        $paTabCount === 4 && $paPanelCount === 4
            && str_contains($paUi, 'data-services-tabs')
            && str_contains($paUi, 'data-tab-default="entries"')
            && str_contains($paUi, 'class="tab active" href="#entries"')
            && str_contains($paUi, 'aria-controls="svc-panel-entries"')
            && str_contains($paUi, 'aria-selected="true">发布入口</a>')
            && str_contains($paUi, 'aria-controls="svc-panel-paths"')
            && str_contains($paUi, 'aria-controls="svc-panel-access"')
            && str_contains($paUi, 'aria-controls="svc-panel-test"')
            && str_contains($paTabSlices['entries'], 'data-action="publish-new"')
            && str_contains($paTabSlices['entries'], '<h3 class="card-title">发布入口</h3>')
            && !str_contains($paTabSlices['entries'], 'publish-settings-card')
            && str_contains($paTabSlices['paths'], 'id="publish-settings-card"')
            && str_contains($paTabSlices['paths'], 'id="pub-static-views"')
            && !str_contains($paTabSlices['paths'], 'publish-access-card')
            && str_contains($paTabSlices['access'], 'id="publish-access-card"')
            && str_contains($paTabSlices['access'], 'id="pub-access-stream-allow"')
            && str_contains($paTabSlices['access'], 'id="publish-access-hint"')
            && str_contains($paTabSlices['paths'], 'id="publish-settings-hint"')
            && str_contains($paTabSlices['test'], 'id="pub-test-ip"')
            && str_contains($paTabSlices['test'], 'id="pub-test-allow"')
            && str_contains($paTabSlices['test'], 'id="pub-test-deny"')
            && str_contains($paTabSlices['test'], 'data-action="publish-test"'),
        '2026-12-29 services page rendered as four tabs with matching panels and default entries',
        json_encode(['tabs' => $paTabCount, 'panels' => $paPanelCount, 'positions' => $paPanelPos], JSON_UNESCAPED_UNICODE)
    );

    // 2026-12-29：ACL 使用多行 textarea，每行一个 IP/CIDR；后端把换行字符串归一为数组。
    $paUiMulti = \Streaming\Http\View::services([
        'services' => [], 'channels' => [],
        'publishSettings' => [
            'settings' => [
                'defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'protocol' => 'both',
                'access' => [
                    'stream' => ['allow' => ['10.0.0.0/8', '192.168.1.0/24'], 'deny' => ['192.0.2.0/24', '198.51.100.0/24']],
                    'admin' => ['allow' => ['10.0.0.0/8', '172.16.0.0/12'], 'deny' => ['203.0.113.7', '203.0.113.8']],
                ],
            ],
            'static' => ['enabled' => true, 'count' => 1, 'exceptions' => 0, 'policy' => 'public'],
            'digest' => 'd', 'hasSettings' => true, 'published' => true, 'exposure' => [], 'tmpfs' => [],
        ],
    ], ['caps' => []]);
    $paNewlineSaved = \Streaming\Kernel\PublishSettings::validate([
        'protocol' => 'both',
        'access' => [
            'stream' => ['allow' => "10.0.0.0/8\n192.168.1.0/24", 'deny' => "192.0.2.0/24\n198.51.100.0/24"],
            'admin' => ['allow' => "10.0.0.0/8\n172.16.0.0/12", 'deny' => "203.0.113.7\n203.0.113.8"],
        ],
    ], $paApp);
    $paLineErr = '';
    try {
        \Streaming\Kernel\PublishSettings::validate([
            'protocol' => 'both',
            'access' => ['stream' => ['allow' => "10.0.0.0/8\nnot-an-ip"]],
        ], $paApp);
    } catch (\Streaming\Kernel\PublishTlsException $e) {
        $paLineErr = $e->getMessage();
    }
    check(
        str_contains($paUiMulti, '<textarea id="pub-access-stream-allow" class="acl-textarea" rows="4"')
            && str_contains($paUiMulti, '<textarea id="pub-access-stream-deny" class="acl-textarea" rows="4"')
            && str_contains($paUiMulti, '<textarea id="pub-access-admin-allow" class="acl-textarea" rows="4"')
            && str_contains($paUiMulti, '<textarea id="pub-access-admin-deny" class="acl-textarea" rows="4"')
            && !str_contains($paUiMulti, '<input id="pub-access-stream-allow"')
            && str_contains($paUiMulti, ">10.0.0.0/8\n192.168.1.0/24</textarea>")
            && str_contains($paUiMulti, ">192.0.2.0/24\n198.51.100.0/24</textarea>")
            && str_contains($paUiMulti, ">10.0.0.0/8\n172.16.0.0/12</textarea>")
            && str_contains($paUiMulti, ">203.0.113.7\n203.0.113.8</textarea>")
            && str_contains($paUiMulti, '<textarea id="pub-test-allow" class="acl-textarea" rows="3"')
            && str_contains($paUiMulti, '<textarea id="pub-test-deny" class="acl-textarea" rows="3"')
            && str_contains($paUiMulti, '每行一个 IP/CIDR')
            && ($paNewlineSaved['access']['stream']['allow'] ?? []) === ['10.0.0.0/8', '192.168.1.0/24']
            && ($paNewlineSaved['access']['stream']['deny'] ?? []) === ['192.0.2.0/24', '198.51.100.0/24']
            && ($paNewlineSaved['access']['admin']['allow'] ?? []) === ['10.0.0.0/8', '172.16.0.0/12']
            && ($paNewlineSaved['access']['admin']['deny'] ?? []) === ['203.0.113.7', '203.0.113.8']
            && str_contains($paLineErr, 'publish.access.stream.allow')
            && str_contains($paLineErr, '第 2 行')
            && str_contains($paLineErr, 'not-an-ip'),
        '2026-12-29 services ACL fields are multiline textareas, invalid newline reports line, and payloads normalize to arrays',
        json_encode(['normalized' => $paNewlineSaved['access'] ?? null], JSON_UNESCAPED_UNICODE)
    );

    // 2026-12-29：app.js 实现 4 标签 hash 切换并保留保存 payload/多行字段。
    $paJsTabs = (string)file_get_contents($root . '/public/assets/app.js');
    check(
        str_contains($paJsTabs, '["entries", "paths", "access", "test"]')
            && str_contains($paJsTabs, 'data-services-tab')
            && str_contains($paJsTabs, 'data-services-panel')
            && str_contains($paJsTabs, 'activateServicesTab')
            && str_contains($paJsTabs, 'hashchange')
            && str_contains($paJsTabs, 'window.history.replaceState(null, "", "#" + name)')
            && str_contains($paJsTabs, 'splitAccessList("pub-access-stream-allow")')
            && str_contains($paJsTabs, 'splitAccessList("pub-access-admin-deny")')
            && str_contains($paJsTabs, 'id="pb-allow" class="acl-textarea"')
            && str_contains($paJsTabs, 'id="pb-deny" class="acl-textarea"')
            && str_contains($paJsTabs, 's.allow.join("\\n")')
            && str_contains($paJsTabs, 'publish-access-hint')
            && str_contains($paJsTabs, 'setPublishHint')
            && !str_contains($paJsTabs, 'const hint = document.getElementById("publish-settings-hint")'),
        '2026-12-29 app.js wires services tabs hash switching, multiline ACL payload and visible access hints',
        json_encode(['hasTabs' => str_contains($paJsTabs, 'activateServicesTab'), 'hasTextarea' => str_contains($paJsTabs, 'acl-textarea')], JSON_UNESCAPED_UNICODE)
    );

    // 2026-12-29：版本号统一从 VERSION 动态读取（断言不写死具体版本号）。
    $paVersion = trim((string)file_get_contents($root . '/VERSION'));
    check(
        $paVersion !== '' && str_contains($paUi, 'live-transcoder ' . $paVersion . '<br>'),
        '2026-12-29 app version shown from VERSION in sidebar',
        json_encode(['version' => $paVersion], JSON_UNESCAPED_UNICODE)
    );

    // 既有 intranet/custom 自动入口在所有手动入口操作/重算后不得被改成 public。
    $paReg = new \Streaming\Kernel\PublishRegistry($cTmp . '/config/publish.json');
    $paRegOld = $paReg->all();
    $paReg->upsert(['id' => 'auto-qa-intra', 'channel' => 'qaintra', 'channel_id' => 'qaintra1', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/qaintra1', 'target' => '/tmp/qaintra', 'url' => '/qaintra1/playlist.m3u8', 'access' => 'intranet', 'allow' => ['10.0.0.0/8'], 'deny' => [], 'auto_publish' => true]);
    $paRecompute = new ReflectionMethod($cServer, 'recomputeAutoAccess');
    $paRecompute->setAccessible(true);
    $paRecompute->invoke($cServer, 'qaintra');
    $paAutoAfter = $paReg->find('auto-qa-intra');
    // 添加同频道/同 target 的手动 public 入口后再删除：自动入口必须始终保持 intranet 与 allow。
    $paManualIntra = ['id' => 'manual-qa-intra', 'channel' => 'qaintra', 'channel_id' => 'qaintra1', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/qaintra1', 'target' => '/tmp/qaintra', 'url' => '/qaintra1/playlist.m3u8', 'access' => 'public', 'allow' => [], 'deny' => []];
    $paReg->upsert($paManualIntra);
    $paRecompute->invoke($cServer, 'qaintra');
    $paAutoWithManual = $paReg->find('auto-qa-intra');
    $paReg->delete('manual-qa-intra');
    $paRecompute->invoke($cServer, 'qaintra');
    $paAutoAfterDelete = $paReg->find('auto-qa-intra');
    // public 自动入口加/删手动 intranet 入口也保持自身 public。
    $paReg->upsert(['id' => 'auto-qa-pub', 'channel' => 'qapub', 'channel_id' => 'qapub1', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/qapub1', 'target' => '/tmp/qapub', 'url' => '/qapub1/playlist.m3u8', 'access' => 'public', 'allow' => [], 'deny' => [], 'auto_publish' => true]);
    $paReg->upsert(['id' => 'manual-qa-pub', 'channel' => 'qapub', 'channel_id' => 'qapub1', 'output' => 'hls', 'kind' => 'HLS', 'mode' => 'frampp-subpath', 'path' => '/qapub1', 'target' => '/tmp/qapub', 'url' => '/qapub1/playlist.m3u8', 'access' => 'intranet', 'allow' => ['10.0.0.0/8'], 'deny' => []]);
    $paRecompute->invoke($cServer, 'qapub');
    $paAutoPubWithManual = $paReg->find('auto-qa-pub');
    $paReg->delete('manual-qa-pub');
    $paRecompute->invoke($cServer, 'qapub');
    $paAutoPubAfter = $paReg->find('auto-qa-pub');
    // 自动入口重建/更新时同样只沿用旧自动入口策略，不把手动 public 写回；新建自动入口默认 public。
    $paPolicyMethod = new ReflectionMethod($cServer, 'publishAccessPolicyFor');
    $paPolicyMethod->setAccessible(true);
    $paPolicyKeep = (array)$paPolicyMethod->invoke($cServer, 'qaintra', 'qaintra1', '/tmp/qaintra', [$paAutoAfter, $paManualIntra], $paAutoAfter);
    $paPolicyNew = (array)$paPolicyMethod->invoke($cServer, 'qaintra', 'qaintra1', '/tmp/qaintra', [$paManualIntra], null);
    $paReg->save($paRegOld);
    check(
        is_array($paAutoAfter) && ($paAutoAfter['access'] ?? '') === 'intranet'
            && ($paAutoAfter['allow'] ?? []) === ['10.0.0.0/8']
            && is_array($paAutoWithManual) && ($paAutoWithManual['access'] ?? '') === 'intranet'
            && is_array($paAutoAfterDelete) && ($paAutoAfterDelete['access'] ?? '') === 'intranet'
            && ($paAutoAfterDelete['allow'] ?? []) === ['10.0.0.0/8']
            && is_array($paAutoPubWithManual) && ($paAutoPubWithManual['access'] ?? '') === 'public'
            && is_array($paAutoPubAfter) && ($paAutoPubAfter['access'] ?? '') === 'public'
            && ($paPolicyKeep['access'] ?? '') === 'intranet'
            && ($paPolicyKeep['allow'] ?? []) === ['10.0.0.0/8']
            && ($paPolicyNew['access'] ?? '') === 'public',
        '2026-12-28 manual public add/delete does not overwrite intranet auto entry policy',
        json_encode(['initial' => $paAutoAfter, 'withManual' => $paAutoWithManual, 'afterDelete' => $paAutoAfterDelete, 'pubAfter' => $paAutoPubAfter, 'policyKeep' => $paPolicyKeep, 'policyNew' => $paPolicyNew], JSON_UNESCAPED_UNICODE)
    );

    // 2026-12-28（E2E）：新建默认频道自动发布时，HLS 兼容别名已建立但 playlist 尚未落盘（悬空），不得拒绝。
    $autoAliasId = 'aliashang';
    $autoAliasRoot = (string)(\Streaming\Kernel\PublishSettings::resolve($autoRegistry->settings())['root'] ?? $autoRoot);
    $autoAliasDir = rtrim($autoAliasRoot, '/\\') . '/' . $autoAliasId;
    @mkdir($autoAliasDir, 0700, true);
    $autoAliasLink = @symlink('playlist.m3u8', $autoAliasDir . '/master.m3u8');
    $autoAliasSave = $autoServer->handle([
        'request_id' => 'auto-alias-dangling', 'actor' => 'test', 'action' => 'config.save',
        'payload' => ['channel' => 'aliasdang', 'channel_id' => $autoAliasId, 'raw' => $autoRaw, 'if_digest' => ''],
    ]);
    $autoAliasEntry = null;
    foreach ($autoRegistry->all() as $candidateEntry) {
        if (($candidateEntry['channel'] ?? '') === 'aliasdang' && !empty($candidateEntry['auto_publish'])) {
            $autoAliasEntry = $candidateEntry;
            break;
        }
    }
    $autoAliasLinkAfterSave = is_link($autoAliasDir . '/master.m3u8');
    $autoAliasCleanup = $autoServer->handle([
        'request_id' => 'auto-alias-cleanup', 'actor' => 'test', 'action' => 'config.delete',
        'payload' => ['channel' => 'aliasdang'],
    ]);
    @unlink($autoAliasDir . '/master.m3u8');
    @rmdir($autoAliasDir);
    check(
        !$autoAliasLink
            || (($autoAliasSave['ok'] ?? false) === true
                && ($autoAliasSave['data']['publish']['ok'] ?? false) === true
                && is_array($autoAliasEntry)
                && ($autoAliasEntry['target'] ?? '') === $autoAliasDir
                && $autoAliasLinkAfterSave
                && ($autoAliasCleanup['ok'] ?? false) === true),
        '2026-12-28 auto publish accepts dangling same-dir HLS alias on channel creation',
        json_encode(['saveOk' => $autoAliasSave['ok'] ?? null, 'publish' => $autoAliasSave['data']['publish'] ?? null, 'entry' => $autoAliasEntry, 'cleanup' => $autoAliasCleanup['ok'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    // ===== 2026-12-28：总览页主机资源历史曲线（HostSampler 非阻塞差分 / host_metrics_samples / HostSeries / UI） =====
    $hostProcRoot = $tmp . '/host-proc';
    @mkdir($hostProcRoot . '/net', 0700, true);
    @mkdir($tmp . '/sys/class/net/eth0', 0700, true);
    @mkdir($tmp . '/sys/class/net/lo', 0700, true);
    file_put_contents($tmp . '/sys/class/net/eth0/speed', "100\n");
    file_put_contents($tmp . '/sys/class/net/lo/speed', "1000\n");
    $hostCpu1 = "cpu  100 0 0 100 0 0 0 0 0 0\ncpu0 50 0 0 50 0 0 0 0 0 0\n";
    $hostCpu2 = "cpu  120 0 0 160 0 0 0 0 0 0\ncpu0 60 0 0 80 0 0 0 0 0 0\n";
    file_put_contents($hostProcRoot . '/stat', $hostCpu1);
    file_put_contents($hostProcRoot . '/meminfo', "MemTotal: 2000 kB\nMemAvailable: 1000 kB\n");
    file_put_contents(
        $hostProcRoot . '/net/dev',
        "Inter-|   Receive                                                |  Transmit\n"
        . " face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets errs drop fifo colls carrier compressed\n"
        . "    lo: 900 0 0 0 0 0 0 0 900 0 0 0 0 0 0 0\n"
        . "  eth0: 1000 0 0 0 0 0 0 0 2000 0 0 0 0 0 0 0\n"
    );
    $hostFast = new \Streaming\Kernel\HostSampler($hostProcRoot, 'no-such-gpu-tool', 1000, null, 5);
    $hostFirst = $hostFast->sampleFast(1000.0);
    check(
        ($hostFirst['cpu']['available'] ?? false) === true
            && array_key_exists('percent', $hostFirst['cpu']) && $hostFirst['cpu']['percent'] === null
            && ($hostFirst['memory']['used_percent'] ?? -1) === 50.0
            && array_key_exists('rx_bytes_per_sec', $hostFirst['network']) && $hostFirst['network']['rx_bytes_per_sec'] === null
            && ($hostFirst['gpu']['available'] ?? true) === false,
        '2026-12-28 host fast sampler first sample has no fabricated cpu/net',
        json_encode($hostFirst, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    file_put_contents($hostProcRoot . '/stat', $hostCpu2);
    file_put_contents(
        $hostProcRoot . '/net/dev',
        "Inter-|   Receive                                                |  Transmit\n"
        . " face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets errs drop fifo colls carrier compressed\n"
        . "    lo: 999999 0 0 0 0 0 0 0 999999 0 0 0 0 0 0 0\n"
        . "  eth0: 1251000 0 0 0 0 0 0 0 502000 0 0 0 0 0 0 0\n"
    );
    $hostSecond = $hostFast->sampleFast(1002.0);
    $hostIfaceNet = \Streaming\Kernel\HostSampler::parseNetDevInterfaces(
        "Inter-| Receive | Transmit\n"
        . "    lo: 999999 0 0 0 0 0 0 0 999999 0 0 0 0 0 0 0\n"
        . "  eth0: 1251000 0 0 0 0 0 0 0 502000 0 0 0 0 0 0 0\n"
    );
    check(
        ($hostSecond['cpu']['percent'] ?? -1) === 25.0
            && ($hostSecond['network']['rx_bytes_per_sec'] ?? -1) === 625000.0
            && ($hostSecond['network']['tx_bytes_per_sec'] ?? -1) === 250000.0
            && ($hostSecond['network']['link_available'] ?? false) === true
            && ($hostSecond['network']['link_pct'] ?? -1) === 5.0
            && ($hostSecond['cpu']['cores'] ?? 0) === 1
            && \Streaming\Kernel\HostSampler::countCpuCores($hostCpu1) === 1
            && ($hostIfaceNet['eth0']['rx'] ?? 0) === 1251000
            && ($hostIfaceNet['lo']['tx'] ?? 0) === 999999,
        '2026-12-28 host fast sampler computes cpu/net deltas and link percent excluding lo',
        json_encode($hostSecond, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    // GPU 子进程超时：nvidia-smi 挂起时必须返回不可用而不是阻塞主循环。
    $slowGpu = $tmp . '/slow-nvidia.sh';
    file_put_contents($slowGpu, "#!/bin/sh\nexec sleep 5\n");
    @chmod($slowGpu, 0755);
    $slowSampler = new \Streaming\Kernel\HostSampler($hostProcRoot, $slowGpu, 1000, null, 5, 0.2);
    $slowStarted = microtime(true);
    $slowGpuRes = $slowSampler->gpu();
    $slowElapsed = microtime(true) - $slowStarted;
    check(
        ($slowGpuRes['available'] ?? true) === false
            && str_contains((string)($slowGpuRes['reason'] ?? ''), '超时')
            && $slowElapsed < 2.0
            && \Streaming\Kernel\HostSeries::sampleSeconds(['host_sample_seconds' => 7]) === 7
            && \Streaming\Kernel\HostSeries::sampleSeconds(['host' => ['sample_seconds' => 3], 'host_sample_seconds' => 7]) === 3,
        '2026-12-28 host sampler gpu timeout and sample interval fallback',
        json_encode(['gpu' => $slowGpuRes, 'elapsed' => $slowElapsed], JSON_UNESCAPED_UNICODE)
    );
    $hostSeriesStore = \Streaming\Infrastructure\StateStore::open($tmp . '/host-series.sqlite');
    $hostCols = [];
    foreach ($hostSeriesStore->pdo()->query('PRAGMA table_info(host_metrics_samples)')->fetchAll() as $hostCol) {
        $hostCols[(string)$hostCol['name']] = true;
    }
    check(
        isset($hostCols['cpu_pct'], $hostCols['mem_pct'], $hostCols['net_rx_bps'], $hostCols['net_tx_bps'], $hostCols['gpu_pct'], $hostCols['gpu_available'])
            && $hostCols['extra'] === true,
        '2026-12-28 host_metrics_samples table migrated with cpu/mem/net/gpu columns',
        implode(',', array_keys($hostCols))
    );
    $hostNow = time();
    $hostSeriesStore->addHostSample(array_merge(\Streaming\Kernel\HostSeries::rowFromSample($hostSecond), ['at' => $hostNow]));
    $hostSeriesStore->addHostSample([
        'at' => $hostNow - 90000, 'cpu_pct' => 10.0, 'mem_pct' => 20.0,
        'mem_used_bytes' => 100, 'mem_total_bytes' => 1000, 'disk_pct' => 30.0,
        'net_rx_bps' => 1000.0, 'net_tx_bps' => 500.0, 'net_link_pct' => 1.0,
        'net_link_available' => 1, 'gpu_pct' => null, 'gpu_mem_used_mb' => null,
        'gpu_mem_total_mb' => null, 'gpu_available' => 0,
        'extra' => ['gpu_reason' => '无 GPU'],
    ]);
    $hostSeriesStore->pdo()->beginTransaction();
    for ($hi = 0; $hi < 900; $hi++) {
        $hat = $hostNow - 1800 + $hi * 2;
        $hostSeriesStore->addHostSample([
            'at' => $hat, 'cpu_pct' => (float)($hi % 100), 'mem_pct' => 40.0 + ($hi % 10),
            'mem_used_bytes' => 400000, 'mem_total_bytes' => 1000000, 'disk_pct' => 50.0,
            'net_rx_bps' => 1000.0 + $hi, 'net_tx_bps' => 500.0 + ($hi % 50),
            'net_link_pct' => 2.0, 'net_link_available' => 1,
            'gpu_pct' => null, 'gpu_mem_used_mb' => null, 'gpu_mem_total_mb' => null,
            'gpu_available' => 0, 'extra' => ['gpu_reason' => '未检测到 nvidia-smi'],
        ]);
    }
    $hostSeriesStore->pdo()->commit();
    $hostSeries30 = \Streaming\Kernel\HostSeries::build($hostSeriesStore, '30m', $hostNow, 2);
    $hostSeries24 = \Streaming\Kernel\HostSeries::build($hostSeriesStore, '24h', $hostNow, 2);
    check(
        ($hostSeries30['range'] ?? '') === '30m'
            && ($hostSeries30['interval'] ?? 0) >= 3
            && ($hostSeries30['max_points'] ?? 9999) <= 720
            && ($hostSeries30['max_points'] ?? 0) >= 500
            && count($hostSeries30['series']['cpu'] ?? []) > 0
            && ($hostSeries30['available']['cpu'] ?? false) === true
            && ($hostSeries30['available']['gpu'] ?? true) === false
            && str_contains((string)($hostSeries30['reasons']['gpu'] ?? ''), 'nvidia-smi')
            && ($hostSeries24['max_points'] ?? 9999) <= 720
            && ($hostSeries24['latest']['at'] ?? 0) === $hostNow,
        '2026-12-28 host series downsamples <=720 points and reports availability/reasons',
        json_encode([
            'range' => $hostSeries30['range'] ?? null, 'interval' => $hostSeries30['interval'] ?? null,
            'max_points' => $hostSeries30['max_points'] ?? null, 'max24' => $hostSeries24['max_points'] ?? null,
            'available' => $hostSeries30['available'] ?? null, 'reasons' => $hostSeries30['reasons'] ?? null,
        ], JSON_UNESCAPED_UNICODE)
    );
    $hostPrunedOld = $hostSeriesStore->pruneHostSamples(86400, 0);
    $hostCountAfterRetention = $hostSeriesStore->countHostSamples();
    $hostPrunedRows = $hostSeriesStore->pruneHostSamples(86400, 500);
    check(
        $hostPrunedOld >= 1 && $hostCountAfterRetention === 901 && $hostPrunedRows >= 401
            && $hostSeriesStore->countHostSamples() === 500,
        '2026-12-28 host samples retention and max-row pruning',
        'old=' . $hostPrunedOld . ' afterRetention=' . $hostCountAfterRetention . ' trimmed=' . $hostPrunedRows . ' left=' . $hostSeriesStore->countHostSamples()
    );
    $hostEmptyStore = \Streaming\Infrastructure\StateStore::open($tmp . '/host-empty.sqlite');
    $hostEmptySeries = \Streaming\Kernel\HostSeries::build($hostEmptyStore, '5m', $hostNow, 2);
    $hostInvalidRange = '';
    try {
        \Streaming\Kernel\HostSeries::build($hostEmptyStore, '2d', $hostNow, 2);
    } catch (\InvalidArgumentException $e) {
        $hostInvalidRange = $e->getMessage();
    }
    check(
        array_key_exists('latest', $hostEmptySeries) && $hostEmptySeries['latest'] === null
            && array_key_exists('sample_at', $hostEmptySeries) && $hostEmptySeries['sample_at'] === null
            && ($hostEmptySeries['sampling']['active'] ?? true) === false
            && str_contains((string)($hostEmptySeries['reasons']['cpu'] ?? ''), '暂无采样数据')
            && str_contains($hostInvalidRange, 'range'),
        '2026-12-28 host series empty state and invalid range',
        json_encode(['empty' => $hostEmptySeries['reasons'] ?? null, 'invalid' => $hostInvalidRange], JSON_UNESCAPED_UNICODE)
    );

    // 总览 SSR、曲线静态资源与 daemon/API 接线断言。
    $store->addHostSample([
        'at' => time(), 'cpu_pct' => 12.5, 'mem_pct' => 45.0,
        'mem_used_bytes' => 450000000, 'mem_total_bytes' => 1000000000, 'disk_pct' => 60.0,
        'net_rx_bps' => 200000.0, 'net_tx_bps' => 100000.0, 'net_link_pct' => 3.5,
        'net_link_available' => 1, 'gpu_pct' => null, 'gpu_mem_used_mb' => null,
        'gpu_mem_total_mb' => null, 'gpu_available' => 0, 'extra' => ['gpu_reason' => '未检测到 GPU'],
    ]);
    $hostDashMethod = new ReflectionMethod($kernel, 'dashboardData');
    $hostDashData = (array)$hostDashMethod->invoke($kernel);
    $hostDashHtml = \Streaming\Http\View::dashboard($hostDashData, $viewCtx);
    $hostLoginHtml = \Streaming\Http\View::login('', 'csrf', false);
    $hostHttpSrc = (string)file_get_contents($root . '/src/Http/HttpKernel.php');
    $hostDaemonSrc = (string)file_get_contents($root . '/bin/transcoderd');
    $hostViewSrc = (string)file_get_contents($root . '/src/Http/View.php');
    $hostJsSrc = (string)file_get_contents($root . '/public/assets/app.js');
    $hostCssSrc = (string)file_get_contents($root . '/public/assets/app.css');
    // BL-10（2026-12-30）：鉴权改为 resolvePrincipal（兼容令牌/API Key/会话）；host 路由仍须在其后。
    $hostAuthPos = strpos($hostHttpSrc, '$principal = $this->resolvePrincipal();');
    $hostRoutePos = strpos($hostHttpSrc, '/api/v1/host/metrics');
    check(
        is_array($hostDashData['hostSeries'] ?? null)
            && ($hostDashData['hostSeries']['latest']['cpu_pct'] ?? null) === 12.5
            && str_contains($hostDashHtml, 'id="host-monitor"')
            && str_contains($hostDashHtml, 'data-host-metric="cpu"')
            && str_contains($hostDashHtml, 'data-host-metric="memory"')
            && str_contains($hostDashHtml, 'data-host-metric="network"')
            && str_contains($hostDashHtml, 'data-host-metric="gpu"')
            && str_contains($hostDashHtml, 'data-host-range="24h"')
            && str_contains($hostDashHtml, 'id="host-series-init"')
            && str_contains($hostDashHtml, '/assets/app.js?v=')
            && str_contains($hostDashHtml, '/assets/app.css?v=')
            && str_contains($hostLoginHtml, '/assets/app.css?v=')
            && str_contains($hostCssSrc, '.host-charts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }')
            && str_contains($hostCssSrc, 'max-width: 759px')
            && !str_contains($hostCssSrc, 'max-width: 1279px')
            && !str_contains($hostCssSrc, '.host-chart-now strong { font-size: 18px; }')
            && str_contains($hostCssSrc, 'height: 100px')
            && str_contains($hostCssSrc, 'gap: 10px')
            && $hostAuthPos !== false && $hostRoutePos !== false && $hostRoutePos > $hostAuthPos
            && str_contains($hostDaemonSrc, "host.sample")
            && str_contains($hostDaemonSrc, 'HostSeries::rowFromSample')
            && str_contains($hostDaemonSrc, 'pruneHostSamples')
            && str_contains($hostJsSrc, 'host-series-init')
            && str_contains($hostJsSrc, 'document.hidden')
            && str_contains($hostJsSrc, 'host-tooltip')
            && str_contains($hostJsSrc, '采集不可用')
            && str_contains($hostJsSrc, '所选时间范围内暂无采样数据')
            && str_contains($hostJsSrc, '自动启动失败')
            && str_contains($hostHttpSrc, '!is_string($rangeRaw)')
            && str_contains((string)file_get_contents($root . '/src/Kernel/HostSampler.php'), 'runProcess')
            && str_contains($hostCssSrc, '.host-chart-card')
            && str_contains($hostCssSrc, 'linear-gradient')
            && str_contains($hostViewSrc, 'hostChartCard'),
        '2026-12-28 dashboard renders host monitor and wires daemon/API/JS/CSS',
        json_encode([
            'hostSeries' => is_array($hostDashData['hostSeries'] ?? null),
            'routeAfterAuth' => ($hostAuthPos !== false && $hostRoutePos !== false && $hostRoutePos > $hostAuthPos),
        ], JSON_UNESCAPED_UNICODE)
    );

    // ===== W77/T4-80~T4-84：内存盘优先输出、tmpfs 探测/初始化、更严清理、HLS 选项补齐 =====
    $bTmp = $tmp . '/w77';
    @mkdir($bTmp . '/media', 0700, true);
    $bServiceRoot = 'tva-b-' . bin2hex(random_bytes(4));
    $bStorageCfg = ['tmpfs' => ['serviceRoot' => $bServiceRoot, 'preferMount' => ''], 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1];
    $bPaths = ['config' => $root . '/config', 'encoding_params' => $root . '/config/encoding-params', 'tvlist' => $root . '/config/tvlist', 'media' => $bTmp . '/media'];
    $bContext = new RuntimeContext(
        root: $root,
        paths: $bPaths,
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        storage: $bStorageCfg,
    );
    $bBase = "#type transcode\n#enabled false\n#inputs.0.kind test\n#inputs.0.test.pattern color\n"
        . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-360\n";
    $bApp = ['storage' => $bStorageCfg];
    $bLinux = DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm') && is_writable('/dev/shm')
        && \Streaming\Infrastructure\StorageGuard::isTmpfs('/dev/shm') === true;
    $bDetect = \Streaming\Infrastructure\TmpfsManager::detect($bApp);
    check(
        is_array($bDetect['mounts']) && $bDetect['serviceRoot'] === $bServiceRoot
            && !in_array('/', array_column($bDetect['mounts'], 'mount'), true)
            && \Streaming\Infrastructure\TmpfsManager::settings($bApp)['memorySweepSeconds'] === 15
            && \Streaming\Infrastructure\TmpfsManager::settings($bApp)['memoryHotInterval'] === 1,
        'w77 tmpfs detect filters root and defaults sweep/hot intervals'
    );
    @file_put_contents($bTmp . '/no-mounts', "none / ext4 rw 0 0\n");
    $bNoMountApp = ['storage' => ['tmpfs' => ['serviceRoot' => $bServiceRoot, 'preferMount' => '', 'procMounts' => $bTmp . '/no-mounts']]];
    $bNoMountDetect = \Streaming\Infrastructure\TmpfsManager::detect($bNoMountApp);
    check(
        $bNoMountDetect['mounts'] === [] && $bNoMountDetect['default'] === null,
        'w77 tmpfs detect empty mount table'
    );
    $bSelNone = \Streaming\Infrastructure\TmpfsManager::selectMount($bNoMountApp, '');
    check(
        !$bSelNone['ok'] && $bSelNone['code'] === 'storage.tmpfs.unavailable',
        'w77 selectMount unavailable without tmpfs'
    );
    $bSelInvalid = \Streaming\Infrastructure\TmpfsManager::selectMount($bApp, $bTmp . '/not-a-mount');
    check(
        !$bSelInvalid['ok'] && $bSelInvalid['code'] === 'storage.tmpfs.invalid',
        'w77 selectMount invalid explicit mount'
    );
    $bCtxNone = new RuntimeContext(
        root: $root,
        paths: $bPaths,
        ffmpeg: PHP_BINARY,
        ffprobe: PHP_BINARY,
        capabilities: null,
        storage: ['tmpfs' => ['serviceRoot' => $bServiceRoot, 'preferMount' => '', 'procMounts' => $bTmp . '/no-mounts'], 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1],
    );
    $bUnavailMsg = '';
    try {
        $planner->plan($loader->loadString($bBase . "#outputs.0.storage.mode memory\n#storage.maxBytes 1048576\n", 'w77unavail'), $bCtxNone);
    } catch (\Throwable $e) {
        $bUnavailMsg = $e->getMessage();
    }
    check(
        str_contains($bUnavailMsg, 'storage.tmpfs.unavailable'),
        'w77 plan memory output without tmpfs fails with unavailable code',
        $bUnavailMsg
    );
    $bInvalidMsg = '';
    try {
        $planner->plan($loader->loadString($bBase . "#outputs.0.storage.mode memory\n#outputs.0.storage.mount {$bTmp}/nope\n#storage.maxBytes 1048576\n", 'w77inv'), $bContext);
    } catch (\Throwable $e) {
        $bInvalidMsg = $e->getMessage();
    }
    check(
        str_contains($bInvalidMsg, 'storage.tmpfs.invalid'),
        'w77 plan memory output with invalid mount fails with invalid code',
        $bInvalidMsg
    );
    $bDiskPlan = $planner->plan($loader->loadString($bBase . "#outputs.0.storage.mode disk\n", 'w77disk'), $bContext);
    $bDiskId = \Streaming\Kernel\ChannelId::derive('w77disk', static fn (string $c): bool => false);
    check(
        $bDiskPlan->processes[0]->labels['storageMode'] === 'disk'
            && $bDiskPlan->processes[0]->labels['storageType'] === 'disk'
            && $bDiskPlan->processes[0]->labels['hlsDeleteThreshold'] === '3'
            && $bDiskPlan->processes[0]->labels['outputTarget'] === $bTmp . '/media/hls/' . $bDiskId
            && in_array('omit_endlist+delete_segments+temp_file+independent_segments', $bDiskPlan->processes[0]->argv, true),
        'w77 declared disk output defaults media/hls/id, deleteThreshold 3 and default hls flags'
    );
    $bT0 = '';
    try {
        $planner->plan($loader->loadString($bBase . "#outputs.0.deleteThreshold 0\n", 'w77t0'), $bContext);
    } catch (\Throwable $e) {
        $bT0 = $e->getMessage();
    }
    check(str_contains($bT0, 'deleteThreshold'), 'w77 deleteThreshold 0 rejected');
    $bT50 = $planner->plan($loader->loadString($bBase . "#outputs.0.deleteThreshold 50\n", 'w77t50'), $bContext);
    check($bT50->processes[0]->labels['hlsDeleteThreshold'] === '50', 'w77 deleteThreshold 50 accepted');
    $bPdt = $planner->plan($loader->loadString($bBase . "#hls.flags program_date_time\n", 'w77pdt'), $bContext);
    check(
        in_array('omit_endlist+delete_segments+temp_file+independent_segments+program_date_time', $bPdt->processes[0]->argv, true),
        'w77 hls.flags program_date_time optional'
    );
    $bSf = '';
    try {
        $planner->plan($loader->loadString($bBase . "#hls.flags single_file\n", 'w77sf'), $bContext);
    } catch (\Throwable $e) {
        $bSf = $e->getMessage();
    }
    check(
        str_contains($bSf, 'hls.flag.unsupported') && str_contains($bSf, 'temp_file'),
        'w77 hls.flags single_file rejected with supported list',
        $bSf
    );
    $bSs = '';
    try {
        $planner->plan($loader->loadString($bBase . "#hls.segmentSize 1048576\n", 'w77ss'), $bContext);
    } catch (\Throwable $e) {
        $bSs = $e->getMessage();
    }
    check(str_contains($bSs, 'hls.flag.unsupported'), 'w77 hls.segmentSize rejected');
    $bLegacyRoot = $bTmp . '/legacy-root';
    @mkdir($bLegacyRoot, 0700, true);
    $bLegacy = $planner->plan($loader->loadString(
        $bBase . "#storage.type tmpfs\n#storage.root {$bLegacyRoot}\n#storage.maxBytes 1048576\n#preview.enabled true\n",
        'w77legacy'
    ), $bContext);
    $bLegacyPreviewTarget = '';
    foreach ($bLegacy->processes as $bProc) {
        if ($bProc->role === 'preview') {
            $bLegacyPreviewTarget = (string)$bProc->labels['outputTarget'];
        }
    }
    check(
        $bLegacy->processes[0]->labels['storageType'] === 'tmpfs'
            && $bLegacy->processes[0]->labels['storageMode'] === 'memory'
            && $bLegacy->processes[0]->labels['hlsDeleteThreshold'] === '1'
            && $bLegacy->processes[0]->labels['storageRoot'] === $bLegacyRoot
            && $bLegacyPreviewTarget === $bTmp . '/media/preview/' . \Streaming\Kernel\ChannelId::derive('w77legacy', static fn (string $c): bool => false),
        'w77 legacy storage.type tmpfs maps to memory (threshold 1) with disk preview default',
        'preview=' . $bLegacyPreviewTarget
    );
    if ($bLinux) {
        $bMemBase = $bBase . "#outputs.0.storage.mode memory\n#outputs.0.storage.mount /dev/shm\n#storage.maxBytes 1048576\n";
        $bMemPlan = $planner->plan($loader->loadString($bMemBase, 'w77mem'), $bContext);
        $bMemId = \Streaming\Kernel\ChannelId::derive('w77mem', static fn (string $c): bool => false);
        $bMemRoot = '/dev/shm/' . $bServiceRoot . '/' . $bMemId;
        check(
            $bMemPlan->processes[0]->labels['storageType'] === 'tmpfs'
                && $bMemPlan->processes[0]->labels['storageMode'] === 'memory'
                && $bMemPlan->processes[0]->labels['storageMount'] === '/dev/shm'
                && $bMemPlan->processes[0]->labels['hlsDeleteThreshold'] === '1'
                && $bMemPlan->processes[0]->labels['outputTarget'] === $bMemRoot,
            'w77 memory output default root under serviceRoot and deleteThreshold 1',
            (string)$bMemPlan->processes[0]->labels['outputTarget']
        );
        $bMemPrev = $planner->plan($loader->loadString($bMemBase . "#preview.enabled true\n#preview.retention 6h\n", 'w77memp'), $bContext);
        $bMemPrevTarget = '';
        foreach ($bMemPrev->processes as $bProc) {
            if ($bProc->role === 'preview') {
                $bMemPrevTarget = (string)$bProc->labels['outputTarget'];
            }
        }
        check(
            $bMemPrevTarget === $bTmp . '/media/preview/' . \Streaming\Kernel\ChannelId::derive('w77memp', static fn (string $c): bool => false),
            'w77 memory output preview defaults to disk media/preview',
            $bMemPrevTarget
        );
        $bInsuff = '';
        try {
            $planner->plan($loader->loadString($bBase . "#outputs.0.storage.mode memory\n#outputs.0.storage.mount /dev/shm\n#storage.maxBytes 999999999999999\n", 'w77ins'), $bContext);
        } catch (\Throwable $e) {
            $bInsuff = $e->getMessage();
        }
        check(str_contains($bInsuff, 'storage.tmpfs.insufficient'), 'w77 memory quota over 80% available fails with insufficient code', $bInsuff);
        $bPvErr = '';
        try {
            $planner->plan($loader->loadString($bMemBase . "#preview.enabled true\n#preview.path /dev/shm/{$bServiceRoot}-pv\n#preview.retention 35m\n", 'w77pv'), $bContext);
        } catch (\Throwable $e) {
            $bPvErr = $e->getMessage();
        }
        check(str_contains($bPvErr, 'preview.retention.too_long_for_tmpfs'), 'w77 preview on tmpfs rejects retention over 30m', $bPvErr);
        try {
            $bPvOk = $planner->plan($loader->loadString($bMemBase . "#preview.enabled true\n#preview.path /dev/shm/{$bServiceRoot}-pv\n#preview.retention 10m\n", 'w77pv2'), $bContext);
        } catch (\Throwable $e) {
            $bPvOk = null;
        }
        check($bPvOk !== null, 'w77 preview on tmpfs accepts retention <= 30m');
        $bPrep = \Streaming\Infrastructure\TmpfsManager::prepareChannelDir($bApp, '/dev/shm', 'w77a1');
        check(
            $bPrep['ok'] && $bPrep['created'] && is_dir('/dev/shm/' . $bServiceRoot . '/w77a1'),
            'w77 prepare channel dir creates dir'
        );
        $bPrep2 = \Streaming\Infrastructure\TmpfsManager::prepareChannelDir($bApp, '/dev/shm', 'w77a1');
        check($bPrep2['ok'] && !$bPrep2['created'], 'w77 prepare channel dir idempotent');
        if (is_dir('/dev/shm/' . $bServiceRoot)) {
            @symlink('/tmp', '/dev/shm/' . $bServiceRoot . '/w77s1');
            $bSym = \Streaming\Infrastructure\TmpfsManager::prepareChannelDir($bApp, '/dev/shm', 'w77s1');
            check(!$bSym['ok'] && $bSym['code'] === 'storage.tmpfs.invalid', 'w77 prepare rejects symlink escape');
            @unlink('/dev/shm/' . $bServiceRoot . '/w77s1');
        }
        file_put_contents('/dev/shm/' . $bServiceRoot . '/w77a1/x.ts', 'x');
        $bClear = \Streaming\Infrastructure\TmpfsManager::clearChannelDir($bApp, '/dev/shm', 'w77a1');
        check(
            $bClear['ok'] && $bClear['removed'] >= 1 && is_dir('/dev/shm/' . $bServiceRoot . '/w77a1')
                && !is_file('/dev/shm/' . $bServiceRoot . '/w77a1/x.ts'),
            'w77 clear channel dir empties content and keeps dir'
        );
        $bUnref = \Streaming\Infrastructure\TmpfsManager::prepareChannelDir($bApp, '/dev/shm', 'w77zz');
        $bClean = \Streaming\Infrastructure\TmpfsManager::cleanupUnreferenced($bApp, ['w77a1']);
        check(
            $bUnref['ok'] && in_array('/dev/shm/' . $bServiceRoot . '/w77zz', $bClean['removed'], true)
                && is_dir('/dev/shm/' . $bServiceRoot . '/w77a1'),
            'w77 cleanup removes only unreferenced channel dirs'
        );
        $bRem = \Streaming\Infrastructure\TmpfsManager::removeChannelDir($bApp, '/dev/shm', 'w77a1');
        check($bRem['ok'] && !is_dir('/dev/shm/' . $bServiceRoot . '/w77a1'), 'w77 remove channel dir');
        @rmdir('/dev/shm/' . $bServiceRoot);
    } else {
        check(true, 'w77 linux tmpfs memory output tests skipped (no /dev/shm tmpfs)');
    }
    // T4-82：内存输出兜底窗口 15s（磁盘 60s）、启动前清理、.tmp 临时文件兜底；W67 预览目录取 task preview_dir。
    $bCleanStore = StateStore::open($bTmp . '/cleanup.sqlite');
    $bMemDir = $bTmp . '/cm-mem';
    $bDiskDir = $bTmp . '/cm-disk';
    @mkdir($bMemDir, 0700, true);
    @mkdir($bDiskDir, 0700, true);
    foreach ([[$bMemDir, 'mem'], [$bDiskDir, 'disk']] as [$bDir, $bTag]) {
        file_put_contents($bDir . '/playlist.m3u8', "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:1\n#EXTINF:2,\n000001.ts\n");
        file_put_contents($bDir . '/000001.ts', 'ref');
        file_put_contents($bDir . '/000002.ts', 'old');
        file_put_contents($bDir . '/000003.ts', 'young');
        file_put_contents($bDir . '/000004.ts', 'tmp');
        file_put_contents($bDir . '/x.ts.tmp', 'tmp');
        @touch($bDir . '/playlist.m3u8', time());
        @touch($bDir . '/000001.ts', time() - 3600);
        if ($bTag === 'mem') {
            @touch($bDir . '/000002.ts', time() - 20);
            @touch($bDir . '/000003.ts', time() - 10);
            @touch($bDir . '/000004.ts', time() - 10);
            @touch($bDir . '/x.ts.tmp', time() - 20);
        } else {
            @touch($bDir . '/000002.ts', time() - 30);
            @touch($bDir . '/000003.ts', time() - 70);
            @touch($bDir . '/000004.ts', time() - 30);
            @touch($bDir . '/x.ts.tmp', time() - 70);
        }
    }
    $bCleanStore->upsertChannel('cm', 'transcode', 'd', true);
    $bCleanStore->upsertTask('cm:main', 'cm', 'main', 'on', 'h');
    $bCleanStore->updateTask('cm:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $bMemDir,
        'segment_duration' => 2, 'list_size' => 6, 'delete_threshold' => 1, 'storage_type' => 'tmpfs',
    ]);
    $bCleanStore->upsertChannel('cd', 'transcode', 'd', true);
    $bCleanStore->upsertTask('cd:main', 'cd', 'main', 'on', 'h');
    $bCleanStore->updateTask('cd:main', [
        'state' => 'RUNNING', 'output_kind' => 'hls', 'output_target' => $bDiskDir,
        'segment_duration' => 2, 'list_size' => 6, 'delete_threshold' => 3, 'storage_type' => 'disk',
    ]);
    $bCleanup = new \Streaming\Infrastructure\CleanupManager($bCleanStore);
    $bMemSwept = $bCleanup->sweepSegments(null, null, true);
    check(
        ($bMemSwept['channels'] ?? []) === ['cm']
            && is_file($bMemDir . '/000001.ts') && !is_file($bMemDir . '/000002.ts')
            && is_file($bMemDir . '/000003.ts') && is_file($bMemDir . '/000004.ts')
            && !is_file($bMemDir . '/x.ts.tmp') && is_file($bDiskDir . '/000002.ts'),
        'w77 memory sweep uses 15s window and cleans stale tmp files',
        json_encode($bMemSwept)
    );
    $bDiskSwept = $bCleanup->sweepSegments(null, 'cd', false);
    check(
        is_file($bDiskDir . '/000002.ts') && is_file($bDiskDir . '/000001.ts')
            && !is_file($bDiskDir . '/000003.ts') && is_file($bDiskDir . '/000004.ts')
            && !is_file($bDiskDir . '/x.ts.tmp'),
        'w77 disk sweep still uses 60s window',
        json_encode($bDiskSwept)
    );
    $bPrevDir = $bTmp . '/cm-preview';
    @mkdir($bPrevDir, 0700, true);
    file_put_contents($bPrevDir . '/old.jpg', 'old');
    @touch($bPrevDir . '/old.jpg', time() - 200);
    file_put_contents($bPrevDir . '/new.jpg', 'new');
    $bCleanStore->updateTask('cm:main', ['preview_dir' => $bPrevDir, 'preview_retention' => 60]);
    $bPrevSwept = $bCleanup->sweepPreviews(null, false);
    check(
        !is_file($bPrevDir . '/old.jpg') && is_file($bPrevDir . '/new.jpg'),
        'w77 preview sweep uses task preview_dir',
        json_encode($bPrevSwept)
    );
    // 系统页内存盘卡、doctor storage.tmpfs.* 行、daemon 调度源码断言。
    $bSystemHtml = \Streaming\Http\View::system(['storage' => [], 'tmpfs' => $bDetect + ['memorySweepSeconds' => 15, 'memoryHotInterval' => 1]], ['caps' => [], 'profiles' => []]);
    check(
        str_contains($bSystemHtml, '系统内存盘探测') && str_contains($bSystemHtml, 'data-action="tmpfs-prepare"')
            && str_contains($bSystemHtml, 'data-action="tmpfs-cleanup"') && str_contains($bSystemHtml, 'data-action="tmpfs-refresh"'),
        'w77 system page renders tmpfs detection card and actions'
    );
    $bDoctorLines = \Streaming\Kernel\DoctorReport::lines(['tmpfs' => $bDetect + ['memorySweepSeconds' => 15, 'memoryHotInterval' => 1]]);
    $bDoctorText = implode("\n", $bDoctorLines);
    check(
        str_contains($bDoctorText, 'storage.tmpfs.serviceRoot: ' . $bServiceRoot)
            && str_contains($bDoctorText, 'storage.tmpfs.default:')
            && str_contains($bDoctorText, 'storage.tmpfs.recommended:'),
        'w77 doctor outputs storage.tmpfs lines'
    );
    $bDaemonSrc = (string)file_get_contents($root . '/bin/transcoderd');
    check(
        str_contains($bDaemonSrc, '$memoryHotInterval') && str_contains($bDaemonSrc, '$memorySweepSeconds')
            && str_contains($bDaemonSrc, 'sweepSegments($now, null, true)') && str_contains($bDaemonSrc, 'cleanupUnreferenced')
            && str_contains($bDaemonSrc, 'guardTmpfs()'),
        'w77 daemon schedules memory sweep/hot intervals and unreferenced tmpfs cleanup'
    );
    $bHttpSrc = (string)file_get_contents($root . '/src/Http/HttpKernel.php');
    check(
        str_contains($bHttpSrc, '/api/v1/system/tmpfs/prepare') && str_contains($bHttpSrc, '/api/v1/system/tmpfs')
            && str_contains($bHttpSrc, 'defaultChoice') && str_contains($bHttpSrc, 'storageMode'),
        'w77 http kernel exposes tmpfs APIs and quick create storage defaults'
    );


    // 0.6.3/0.7 回归：环境有 node 时对 app.js 执行 node --check（整份脚本语法防回归；无 node 跳过并在输出注明）。
    $jsPath = dirname(__DIR__) . '/public/assets/app.js';
    $nodeBin = '';
    foreach ([getenv('TVA_NODE') ?: '', 'node', 'C:\\Program Files\\nodejs\\node.exe', 'C:/Program Files/nodejs/node.exe'] as $candidate) {
        if ($candidate === '') {
            continue;
        }
        if (str_contains($candidate, '/') || str_contains($candidate, '\\')) {
            if (is_file($candidate)) {
                $nodeBin = $candidate;
                break;
            }
            continue;
        }
        $probe = @shell_exec($candidate . ' --version 2>&1');
        if (is_string($probe) && trim($probe) !== '' && stripos($probe, 'not found') === false && stripos($probe, 'not recognized') === false) {
            $nodeBin = $candidate;
            break;
        }
    }
    if ($nodeBin !== '' && is_file($jsPath)) {
        $jsCheckOut = @shell_exec(escapeshellarg($nodeBin) . ' --check ' . escapeshellarg($jsPath) . ' 2>&1');
        $jsCheckText = is_string($jsCheckOut) ? trim($jsCheckOut) : '';
        check($jsCheckText === '', 'js app.js syntax via node --check (' . $nodeBin . ')', $jsCheckText);
    } else {
        echo "NOTE: node 不可用，跳过 public/assets/app.js 的 node --check 语法检查\n";
        check(true, 'js app.js syntax via node --check (skipped: node not available)');
    }
} catch (\Throwable $e) {
    $fail++;
    echo 'FAIL  exception: ' . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
} finally {
    stopHttpServer($httpProc);
    stopHttpServer($controlProc);
    rmTree($tmp);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
