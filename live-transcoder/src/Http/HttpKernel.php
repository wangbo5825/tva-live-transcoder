<?php

declare(strict_types=1);

namespace Streaming\Http;

use Streaming\Contract\ChannelConfig;
use Streaming\Contract\RuntimeContext;
use Streaming\Control\ControlClient;
use Streaming\Control\ControlUnavailable;
use Streaming\Infrastructure\StateStore;
use Streaming\Kernel\AlertEvaluator;
use Streaming\Kernel\ApiKey;
use Streaming\Kernel\ApiOpenApi;
use Streaming\Kernel\ConfigException;
use Streaming\Kernel\ConfigLoader;
use Streaming\Kernel\ExtensionRegistry;
use Streaming\Kernel\PluginRegistry;
use Streaming\Kernel\ReconcileEngine;

final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }
}

/**
 * HTTP 入口：只读查询直接读 SQLite / tvlist，写操作统一转发给控制 socket。
 */
final class HttpKernel
{
    private bool $isApi = false;

    /** 当前 API 请求主体：legacy|apikey|session|invalid|none（BL-10，2026-12-30）。 */
    private string $principal = 'none';

    /** API Key 认证成功时的数据库行（仅用于 scope 判断，不含明文）。 */
    private ?array $apiKeyRow = null;

    private readonly AdminUserStore $users;

    public function __construct(
        private readonly array $config,
        private readonly StateStore $store,
        private readonly ReconcileEngine $engine,
        private readonly ControlClient $control,
        private readonly RuntimeContext $context,
        ?AdminUserStore $users = null,
        private readonly ?ExtensionRegistry $extensions = null,
    ) {
        $this->users = $users ?? new AdminUserStore(self::adminUserPath($config));
    }

    /**
     * 也支持 config.auth.file 显式覆盖。
     *
     * @param array<string,mixed> $config
     */
    public static function adminUserPath(array $config): string
    {
        $explicit = (string)($config['auth']['file'] ?? '');
        if ($explicit !== '') {
            return $explicit;
        }
        $statePath = (string)($config['paths']['state'] ?? '');
        $dir = $statePath !== ''
            ? dirname($statePath)
            : rtrim((string)($config['paths']['root'] ?? '.'), '/\\') . '/var/state';
        return rtrim($dir, '/\\') . '/admin-user.json';
    }

    public function serve(): void
    {
        $this->startSession();
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = RequestPath::of((string)($_SERVER['REQUEST_URI'] ?? '/'));
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }
        $this->isApi = false;
        $this->principal = 'none';
        $this->apiKeyRow = null;
        if (str_starts_with($path, '/admin/api/')) {
            // 管理面 API 统一在 /admin/api/v1/*，内部按 /api/v1/* 处理。
            $this->isApi = true;
            $path = '/api/' . substr($path, strlen('/admin/api/'));
        } elseif (str_starts_with($path, '/api/')) {
            // 兼容旧调用方（CLI/脚本）；文档路径以 /admin/api 为准。
            $this->isApi = true;
        }

        try {
            // 插件请求中间件（门禁等）：返回响应即拦截，null 放行。
            foreach (($this->extensions?->middlewares() ?? []) as $middleware) {
                $reply = $middleware->handle($method, $path);
                if ($reply !== null) {
                    $this->sendMiddlewareReply($reply);
                    return;
                }
            }
            if ($this->isApi) {
                $this->handleApi($method, $path);
                return;
            }
            $this->handleUi($method, $path);
        } catch (HttpError $e) {
            $this->renderError($e->status, $e->getMessage());
        } catch (\Throwable $e) {
            // 异常细节只进日志：响应体不回显堆栈、文件路径与版本。
            error_log(sprintf('[http] %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine()));
            $this->renderError(500, '服务器内部错误，请查看服务日志');
        }
    }


    private function handleUi(string $method, string $path): void
    {
        // 管理面统一挂 /admin；根路径与旧书签 302 到等价地址。
        if ($path === '/') {
            $this->redirect('/admin');
            return;
        }
        if ($path === '/login') {
            $this->redirect('/admin/signin');
            return;
        }
        if (preg_match('#^/(channels|profiles|services|system|monitor|legacy|account)(/.*)?$#', $path, $m) === 1) {
            $this->redirect('/admin' . $path);
            return;
        }
        if ($path === '/admin') {
            $path = '/';
        } elseif (str_starts_with($path, '/admin/')) {
            $path = substr($path, strlen('/admin'));
            if ($path === '') {
                $path = '/';
            }
        } else {
            throw new HttpError(404, '页面不存在');
        }

        // 插件页面：public 页面（如激活页）未登录也可访问。
        $pages = $this->extensions?->pages() ?? [];
        if (isset($pages[$path])) {
            $page = $pages[$path];
            $methods = array_map('strtoupper', (array)($page['methods'] ?? ['GET']));
            if (!in_array($method, $methods, true)) {
                throw new HttpError(405, '请使用 ' . implode('/', $methods));
            }
            if (empty($page['public']) && !$this->isAuthed()) {
                $this->redirect('/admin/signin');
                return;
            }
            $render = $page['render'];
            $this->htmlResponse((string)$render(['method' => $method, 'path' => $path]));
            return;
        }

        // 未注册的路径直接 404：避免社区版出现插件页面（如激活页）的可访问入口。
        $knownPath = in_array($path, ['/', '/signin', '/logout', '/account/password', '/channels', '/channels/new', '/system', '/system/diagnostics', '/system/api', '/monitor', '/profiles', '/services'], true)
            || preg_match('#^/channels/[^/]+/edit$#', $path) === 1
            || preg_match('#^/channels/[^/]+$#', $path) === 1
            || preg_match('#^/legacy(/.*)?$#', $path) === 1;
        if (!$knownPath) {
            throw new HttpError(404, '页面不存在');
        }

        if ($path === '/signin') {
            if ($method === 'POST') {
                $this->login();
                return;
            }
            if ($this->isAuthed()) {
                $this->redirect('/admin');
                return;
            }
            $this->htmlResponse(View::login('', (string)($_SESSION['csrf'] ?? ''), (string)($_GET['changed'] ?? '') === '1'));
            return;
        }

        if ($path === '/logout') {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST 退出');
            }
            $csrf = (string)($_POST['_csrf'] ?? '');
            if (!hash_equals((string)($_SESSION['csrf'] ?? ''), $csrf)) {
                throw new HttpError(400, 'CSRF 校验失败');
            }
            $_SESSION = [];
            @session_destroy();
            $this->redirect('/admin/signin');
            return;
        }

        if (!$this->isAuthed()) {
            $this->redirect('/admin/signin');
            return;
        }

        if ($path === '/legacy' || str_starts_with($path, '/legacy/')) {
            $this->handleLegacy($method, $path);
            return;
        }

        if ($path === '/account/password') {
            $this->handleAccountPassword($method);
            return;
        }

        $ctx = $this->context();

        if ($path === '/') {
            $data = $this->dashboardData();
            $this->htmlResponse(View::dashboard($data, $ctx));
            return;
        }
        if ($path === '/channels') {
            $this->htmlResponse(View::channels($this->channelListData(), $ctx));
            return;
        }
        if ($path === '/channels/new') {
            // T4-85/T4-89：默认快速配置（5 项）；advanced=1 进入原完整向导并带入已填 5 项。
            $advanced = in_array((string)($_GET['advanced'] ?? ''), ['1', 'true', 'yes'], true);
            $ctx['advanced'] = $advanced;
            $ctx['prefill'] = [
                'name' => trim((string)($_GET['name'] ?? '')),
                'channel_id' => strtolower(trim((string)($_GET['channel_id'] ?? ''))),
                'url' => trim((string)($_GET['url'] ?? '')),
                'profile' => trim((string)($_GET['profile'] ?? '')),
                'description' => str_replace(["\r", "\n"], ' ', trim((string)($_GET['description'] ?? ''))),
            ];
            $this->htmlResponse(View::newChannel($ctx));
            return;
        }
        if (preg_match('#^/channels/([^/]+)/edit$#', $path, $m) === 1) {
            $name = $this->safeName(rawurldecode($m[1]));
            $info = $this->configInfo($name);
            if (!$info['exists']) {
                throw new HttpError(404, "配置不存在: {$name}");
            }
            $info['channel_id'] = $this->channelIdForName($name);
            $this->htmlResponse(View::editChannel($name, $info, $ctx));
            return;
        }
        if ($path === '/system') {
            $this->htmlResponse(View::system($this->systemData(), $ctx));
            return;
        }

        if ($path === '/system/diagnostics') {
            $this->downloadDiagnostics();
            return;
        }
        if ($path === '/system/api') {
            if ($method !== 'GET') {
                throw new HttpError(405, '请使用 GET');
            }
            $this->htmlResponse(View::apiPage($this->apiPageData(), $ctx));
            return;
        }
        if ($path === '/monitor') {
            $this->htmlResponse(View::monitor($this->monitorData(), $ctx));
            return;
        }
        if ($path === '/profiles') {
            $this->htmlResponse(View::profiles($this->profilesData(), $ctx));
            return;
        }
        if ($path === '/services') {
            $this->htmlResponse(View::services($this->publishData(), $ctx));
            return;
        }
        if (preg_match('#^/channels/([^/]+)$#', $path, $m) === 1) {
            $name = $this->safeName(rawurldecode($m[1]));
            $tab = (string)($_GET['tab'] ?? 'overview');
            if (!in_array($tab, ['overview', 'health', 'quality', 'config', 'sources', 'transcode', 'outputs', 'outputruns', 'runs', 'logs', 'preview', 'events'], true)) {
                $tab = 'overview';
            }
            $data = $this->channelPayload($name);
            $data['name'] = $name;
            $data['tab'] = $tab;
            // T4-78：页面级数据（仅 HTML 诊断视图使用；API channelPayload 不返回日志绝对路径）。
            $data['exit_summary'] = $this->buildExitSummary($name);
            $data['run_log_map'] = $this->runLogMap($name);
            $data['reason_open'] = in_array(strtolower((string)($_GET['reason'] ?? '')), ['1', 'true', 'yes'], true);
            if ($tab === 'outputruns') {
                $data['run_output'] = $this->runOutputPageData($name, trim((string)($_GET['run_id'] ?? '')));
            }
            $publishMap = $this->publishMappingData($this->channelIdForName($name));
            $data['publishExposure'] = $publishMap['exposure'][$name] ?? null;
            $data['publishSettings'] = ['settings' => $publishMap['settings'], 'hasSettings' => $publishMap['hasSettings'], 'published' => (bool)($publishMap['published'] ?? false)];
            $data['publish_state'] = $this->publishStateFor($name, is_array($data['publishExposure']) ? $data['publishExposure'] : null, (string)($data['config']['publish_policy'] ?? 'auto'));
            $data['publish'] = $data['publish_state'];
            $this->htmlResponse(View::channelDetail($data, $ctx));
            return;
        }

        throw new HttpError(404, '页面不存在');
    }

    /**
     * 兼容模式（旧版界面）：英文文案，写操作全部经控制面。
     */
    private function handleLegacy(string $method, string $path): void
    {
        $ctx = $this->legacyContext();

        if ($path === '/legacy') {
            if ($method !== 'GET') {
                $this->legacyError('Method Not Allowed', 'Use GET for this page.', 405);
                return;
            }
            $msg = (string)($_GET['msg'] ?? '');
            $this->htmlResponse(LegacyView::list($this->channelListData()['channels'], $msg, $ctx));
            return;
        }

        if ($path === '/legacy/add') {
            if ($method === 'GET') {
                // W65：新建模板的默认输出目录跟随配置的媒体根目录（paths.media）。
                $media = rtrim((string)($this->config['paths']['media'] ?? ''), '/\\');
                $defaultTarget = $media !== '' ? $media . '/hls/new-channel' : '';
                $template = "#type transcode\n#enabled true\n#inputs.0.url rtsp://127.0.0.1/live/new-channel\n"
                    . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile h264-720\n"
                    . ($defaultTarget !== '' ? "#outputs.0.path {$defaultTarget}\n" : '');
                $this->htmlResponse(LegacyView::addForm('', '', $template, $ctx));
                return;
            }
            $this->legacySave($path, true);
            return;
        }

        if (preg_match('#^/legacy/edit/([^/]+)$#', $path, $m) === 1) {
            $name = $this->legacyName(rawurldecode($m[1]));
            if ($name === null) {
                $this->legacyError('Bad Request', 'Invalid channel name.', 422);
                return;
            }
            $info = $this->configInfo($name);
            if (!$info['exists']) {
                $this->legacyError('Not Found', 'Channel not found.', 404);
                return;
            }
            if ($method === 'GET') {
                $this->htmlResponse(LegacyView::editForm($name, (string)$info['raw'], (string)($info['digest'] ?? ''), '', $ctx));
                return;
            }
            $this->legacySave($path, false);
            return;
        }

        if (preg_match('#^/legacy/logs/([^/]+)$#', $path, $m) === 1 && $method === 'GET') {
            $name = $this->legacyName(rawurldecode($m[1]));
            if ($name === null) {
                $this->legacyError('Bad Request', 'Invalid channel name.', 422);
                return;
            }
            $parts = [];
            foreach ($this->logsPayload($name) as $entry) {
                $parts[] = '== ' . (string)($entry['file'] ?? '') . ' ==';
                $parts[] = implode("\n", array_map('strval', is_array($entry['lines'] ?? null) ? $entry['lines'] : []));
            }
            $text = $parts === [] ? 'No logs yet. Start the channel first.' : implode("\n\n", $parts);
            $this->htmlResponse(LegacyView::logs($name, $text, $ctx));
            return;
        }

        if (preg_match('#^/legacy/(start|stop)/([^/]+)$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                $this->legacyError('Method Not Allowed', 'Use the form buttons.', 405);
                return;
            }
            if (!$this->legacyCsrfOk()) {
                $this->legacyError('Forbidden', 'Invalid or expired form token. Reload and try again.', 400);
                return;
            }
            $name = $this->legacyName(rawurldecode($m[2]));
            if ($name === null) {
                $this->legacyError('Bad Request', 'Invalid channel name.', 422);
                return;
            }
            $result = $this->forward($m[1], ['channel' => $name]);
            $ok = (bool)($result['ok'] ?? false);
            $msg = $ok ? ($m[1] === 'start' ? 'Start requested: ' : 'Stop requested: ') . $name
                : 'Action failed: ' . $this->legacyReason($result);
            $this->redirect('/admin/legacy?msg=' . rawurlencode($msg));
            return;
        }

        if (preg_match('#^/legacy/(startall|stopall)$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                $this->legacyError('Method Not Allowed', 'Use the form buttons.', 405);
                return;
            }
            if (!$this->legacyCsrfOk()) {
                $this->legacyError('Forbidden', 'Invalid or expired form token. Reload and try again.', 400);
                return;
            }
            $action = $m[1] === 'startall' ? 'start' : 'stop';
            $done = 0;
            $failed = 0;
            foreach ($this->channelListData()['channels'] as $channel) {
                $name = (string)($channel['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $result = $this->forward($action, ['channel' => $name]);
                if (($result['ok'] ?? false) === true) {
                    $done++;
                } else {
                    $failed++;
                }
            }
            $msg = ucfirst($action) . ' requested for ' . $done . ' channel(s)' . ($failed > 0 ? ', ' . $failed . ' failed' : '') . '.';
            $this->redirect('/admin/legacy?msg=' . rawurlencode($msg));
            return;
        }

        if (preg_match('#^/legacy/del/([^/]+)$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                $this->legacyError('Method Not Allowed', 'Use the Del button.', 405);
                return;
            }
            if (!$this->legacyCsrfOk()) {
                $this->legacyError('Forbidden', 'Invalid or expired form token. Reload and try again.', 400);
                return;
            }
            $name = $this->legacyName(rawurldecode($m[1]));
            if ($name === null) {
                $this->legacyError('Bad Request', 'Invalid channel name.', 422);
                return;
            }
            $result = $this->forward('config.delete', ['channel' => $name]);
            $msg = ($result['ok'] ?? false) === true
                ? 'Channel archived: ' . $name
                : 'Delete failed: ' . $this->legacyReason($result);
            $this->redirect('/admin/legacy?msg=' . rawurlencode($msg));
            return;
        }

        $this->legacyError('Not Found', 'Page not found.', 404);
    }

    /**
     * legacy 的保存（add / edit），冲突与错误统一英文短句。
     */
    private function legacySave(string $path, bool $isAdd): void
    {
        $ctx = $this->legacyContext();
        $name = '';
        if ($isAdd) {
            $name = $this->legacyName((string)($_POST['name'] ?? '')) ?? '';
        } elseif (preg_match('#^/legacy/edit/([^/]+)$#', $path, $m) === 1) {
            $name = $this->legacyName(rawurldecode($m[1])) ?? '';
        }
        $raw = (string)($_POST['raw'] ?? '');
        $ifDigest = (string)($_POST[ApiKeys::IF_DIGEST] ?? '');

        if (!$this->legacyCsrfOk()) {
            $this->legacyError('Forbidden', 'Invalid or expired form token. Reload and try again.', 400);
            return;
        }
        if ($name === '') {
            $this->htmlResponse(LegacyView::addForm('Invalid channel name. Use letters, digits, dot, underscore or dash.', (string)($_POST['name'] ?? ''), $raw, $ctx), 422);
            return;
        }
        if (trim($raw) === '') {
            $msg = 'Configuration is empty.';
            $this->htmlResponse($isAdd
                ? LegacyView::addForm($msg, $name, $raw, $ctx)
                : LegacyView::editForm($name, $raw, $ifDigest, $msg, $ctx), 422);
            return;
        }

        $result = $this->forward('config.save', [
            'channel' => $name,
            'raw' => $raw,
            ApiKeys::IF_DIGEST => $ifDigest,
            'force' => false,
        ]);
        if (($result['ok'] ?? false) === true) {
            $this->redirect('/admin/legacy?msg=' . rawurlencode('Saved channel: ' . $name));
            return;
        }
        $code = (string)($result['code'] ?? '');
        $msg = match ($code) {
            'config.conflict' => 'Configuration was modified by someone else. Reload this page and try again.',
            'config.invalid' => 'Configuration is invalid. Check the tvlist content.',
            'control.unavailable' => 'Control plane is not running. Start transcoderd and try again.',
            default => 'Save failed: ' . $this->legacyReason($result),
        };
        $this->htmlResponse($isAdd
            ? LegacyView::addForm($msg, $name, $raw, $ctx)
            : LegacyView::editForm($name, $raw, $ifDigest, $msg, $ctx), $code === 'config.conflict' ? 409 : 422);
    }

    /**
     * @return array<string,string>
     */
    private function legacyContext(): array
    {
        return [
            'csrf' => (string)($_SESSION['csrf'] ?? ''),
            'user' => $this->currentUser(),
        ];
    }

    private function legacyName(string $name): ?string
    {
        $name = trim($name);
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $name) === 1 ? $name : null;
    }

    private function legacyCsrfOk(): bool
    {
        $csrf = (string)($_POST['_csrf'] ?? '');
        return $csrf !== '' && hash_equals((string)($_SESSION['csrf'] ?? ''), $csrf);
    }

    /**
     * @param array<string,mixed> $result
     */
    private function legacyReason(array $result): string
    {
        $code = (string)($result['code'] ?? 'error');
        return match ($code) {
            'channel.not_found' => 'Channel not found.',
            'config.not_found' => 'Configuration not found.',
            'control.unavailable' => 'Control plane is not running.',
            default => 'see control plane logs (' . $code . ')',
        };
    }

    private function legacyError(string $title, string $text, int $status): void
    {
        $this->htmlResponse(LegacyView::message($title, $text, $this->legacyContext()), $status);
    }

    /**
     * 修改密码（新界面）：校验旧密码经控制面完成，成功后销毁当前会话。
     */
    private function handleAccountPassword(string $method): void
    {
        $ctx = $this->context();
        if ($method === 'GET') {
            $this->htmlResponse(View::accountPassword('', $ctx));
            return;
        }
        if ($method !== 'POST') {
            throw new HttpError(405, '请使用 POST');
        }
        if (!$this->legacyCsrfOk()) {
            $this->htmlResponse(View::accountPassword('表单已过期，请重新提交', $ctx), 400);
            return;
        }
        $current = (string)($_POST['current'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm'] ?? '');
        if (strlen($password) < 8) {
            $this->htmlResponse(View::accountPassword('新密码至少 8 位', $ctx), 422);
            return;
        }
        if ($password !== $confirm) {
            $this->htmlResponse(View::accountPassword('两次输入的新密码不一致', $ctx), 422);
            return;
        }
        if ($current === '') {
            $this->htmlResponse(View::accountPassword('请输入当前密码', $ctx), 422);
            return;
        }

        $result = $this->forward('user.passwd', [
            'username' => $this->currentUser(),
            'current' => $current,
            'password' => $password,
        ]);
        if (($result['ok'] ?? false) !== true) {
            $msg = match ((string)($result['code'] ?? '')) {
                'auth.invalid' => '当前密码不正确',
                'auth.weak' => '新密码至少 8 位',
                'control.unavailable' => 'control plane 未运行，暂时无法修改密码',
                default => '修改失败：' . (string)($result['message'] ?? '未知错误'),
            };
            $this->htmlResponse(View::accountPassword($msg, $ctx), 422);
            return;
        }

        $_SESSION = [];
        @session_destroy();
        $this->redirect('/admin/signin?changed=1');
    }

    private function handleApi(string $method, string $path): void
    {
        if ($method === 'GET' && $path === '/api/v1/health') {
            // spug 约定：健康 200，异常 503。异常 = 状态库完整性异常或守护进程未在运行。
            $health = $this->healthPayload();
            $healthy = ($health['status'] ?? '') === 'ok' && ($health['daemon'] ?? false) === true;
            $this->json(['ok' => $healthy, 'data' => $health], $healthy ? 200 : 503);
            return;
        }

        // OpenAPI 描述公开只读（不含密钥/真实域名），供文档页与外部工具抓取。
        if ($method === 'GET' && $path === '/api/v1/openapi.json') {
            $version = trim((string)@file_get_contents(dirname(__DIR__, 2) . '/VERSION'));
            $this->json(ApiOpenApi::build(
                $version !== '' ? $version : '0.0.0',
                (string)($this->config['api']['session'] ?? 'tva_admin')
            ));
            return;
        }

        $principal = $this->resolvePrincipal();

        // API Key 管理仅管理员会话 + CSRF；兼容令牌/API Key 均不能管理 Key（BL-10）。
        if (str_starts_with($path, '/api/v1/system/api-keys')) {
            $this->handleApiKeyManagement($method, $path, $principal);
            return;
        }

        if ($principal === 'invalid' || $principal === 'none') {
            if ($principal === 'invalid') {
                // 统一口径：格式错误、不存在、已吊销、已过期返回同一 401，不泄露 Key 是否存在。
                $this->json(['ok' => false, 'code' => 'unauthorized', 'message' => '未授权：API 凭证无效、已过期或已吊销'], 401);
                return;
            }
            $configured = trim((string)($this->config['api']['token'] ?? '')) !== '';
            $source = (string)($this->config['api']['token_source'] ?? '');
            $message = $configured
                ? '未授权：请提供 Bearer Token 或登录管理台'
                : ($source === 'invalid'
                    ? '未授权：API 令牌无效（长度不足 8 位），请重新生成 var/state/api-token.txt 或设置 TVA_API_TOKEN'
                    : '未授权：API 令牌未配置（请设置 TVA_API_TOKEN 或运行安装脚本生成 var/state/api-token.txt；开发环境可设 TVA_ENV=dev）');
            $this->json(['ok' => false, 'code' => 'unauthorized', 'message' => $message], 401);
            return;
        }

        // API Key（scope=channels:read）只允许读取频道列表 summary 投影，其它接口一律 403。
        if ($principal === 'apikey') {
            if (
                $method === 'GET'
                && $path === '/api/v1/channels'
                && is_array($this->apiKeyRow)
                && ApiKey::hasScope($this->apiKeyRow, ApiKey::SCOPE_CHANNELS_READ)
            ) {
                $this->respondChannelList(true);
                return;
            }
            $this->json([
                'ok' => false,
                'code' => 'forbidden',
                'message' => '该 API Key 仅允许访问 GET /admin/api/v1/channels（只读）',
            ], 403);
            return;
        }

        $mutating = !in_array($method, ['GET', 'HEAD'], true);
        if ($principal === 'session' && $mutating && !$this->csrfRequestOk()) {
            $this->json(['ok' => false, 'code' => 'csrf_invalid', 'message' => 'CSRF 校验失败，请刷新页面后重试'], 403);
            return;
        }

        // 2026-12-31（1.0.4）：管理面只读预览流/预览图代理。
        // 仅管理员会话 Cookie（同源 <video>/<img> 自动携带）；兼容令牌与 API Key 不开放。
        if (preg_match('#^/api/v1/channels/([^/]+)/preview/(.+)$#', $path, $m) === 1) {
            if (!in_array($method, ['GET', 'HEAD'], true)) {
                throw new HttpError(405, '请使用 GET');
            }
            $this->handlePreviewFile($this->safeName(rawurldecode($m[1])), rawurldecode($m[2]), $principal);
            return;
        }
        if (preg_match('#^/api/v1/channels/([^/]+)/preview-image/([^/]+)$#', $path, $m) === 1) {
            if (!in_array($method, ['GET', 'HEAD'], true)) {
                throw new HttpError(405, '请使用 GET');
            }
            $this->handlePreviewImage($this->safeName(rawurldecode($m[1])), rawurldecode($m[2]), $principal);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/metrics') {
            $this->json(['ok' => true, 'data' => $this->metricsPayload()]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/alerts') {
            $alerts = $this->alerts();
            $this->json(['ok' => true, 'data' => [
                'time' => time(),
                'counts' => AlertEvaluator::counts($alerts),
                'alerts' => $alerts,
            ]]);
            return;
        }

        if ($path === '/api/v1/alert/check') {
            if (!in_array($method, ['GET', 'POST'], true)) {
                throw new HttpError(405, '请使用 GET');
            }
            $alerts = $this->alerts();
            $counts = AlertEvaluator::counts($alerts);
            $critical = $counts['critical'] > 0;
            $warning = $counts['warning'] > 0;
            $this->json([
                'ok' => !$critical,
                // spug 约定：有 critical → 503；只有 warning → 200，但 body 标 warning。
                'status' => $critical ? 'alerting' : ($warning ? 'warning' : 'ok'),
                'time' => time(),
                'counts' => $counts,
                'alerts' => $alerts,
            ], $critical ? 503 : 200);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/system') {
            $this->json(['ok' => true, 'data' => $this->systemData()]);
            return;
        }

        if ($method === 'GET' && ($path === '/api/v1/host/metrics' || $path === '/api/v1/system/host-series')) {
            // 2026-12-28：总览主机资源历史序列（只读；鉴权与其它 API 一致；旧路径保留兼容别名）。
            $rangeRaw = $_GET['range'] ?? \Streaming\Kernel\HostSeries::DEFAULT_RANGE;
            if (!is_string($rangeRaw)) {
                $this->json(['ok' => false, 'code' => 'host_series.invalid_range', 'message' => 'range 必须是字符串'], 422);
                return;
            }
            $range = trim($rangeRaw) !== '' ? trim($rangeRaw) : \Streaming\Kernel\HostSeries::DEFAULT_RANGE;
            try {
                $series = \Streaming\Kernel\HostSeries::build(
                    $this->store,
                    $range,
                    time(),
                    \Streaming\Kernel\HostSeries::sampleSeconds($this->config)
                );
            } catch (\InvalidArgumentException $e) {
                $this->json(['ok' => false, 'code' => 'host_series.invalid_range', 'message' => $e->getMessage()], 422);
                return;
            }
            $this->json(['ok' => true, 'data' => $series]);
            return;
        }

        // T4-80：系统 tmpfs 探测与初始化（幂等；仅已认证管理员）。
        if ($method === 'GET' && $path === '/api/v1/system/tmpfs') {
            $detect = \Streaming\Infrastructure\TmpfsManager::detect($this->config);
            $storageSettings = \Streaming\Infrastructure\TmpfsManager::settings($this->config);
            $detect['memorySweepSeconds'] = $storageSettings['memorySweepSeconds'];
            $detect['memoryHotInterval'] = $storageSettings['memoryHotInterval'];
            $this->json(['ok' => true, 'data' => $detect]);
            return;
        }
        if ($method === 'POST' && $path === '/api/v1/system/tmpfs/prepare') {
            $body = $this->jsonBody();
            $mount = trim((string)($body['mount'] ?? ''));
            $detect = \Streaming\Infrastructure\TmpfsManager::detect($this->config);
            $targets = [];
            if ($mount !== '') {
                $targets[$mount] = true;
            } else {
                foreach ($detect['mounts'] as $entry) {
                    if (!empty($entry['writable'])) {
                        $targets[(string)$entry['mount']] = true;
                    }
                }
            }
            $results = [];
            foreach (array_keys($targets) as $targetMount) {
                $prep = \Streaming\Infrastructure\TmpfsManager::prepareServiceRoot($this->config, (string)$targetMount);
                $results[] = [
                    'mount' => (string)$targetMount, 'ok' => $prep['ok'], 'dir' => $prep['dir'],
                    'code' => $prep['code'], 'error' => $prep['error'],
                ];
            }
            $ok = $results !== [] && !in_array(false, array_column($results, 'ok'), true);
            $this->json([
                'ok' => $ok,
                'code' => $ok ? 'ok' : (\Streaming\Infrastructure\TmpfsManager::detect($this->config)['mounts'] === [] ? 'storage.tmpfs.unavailable' : 'storage.tmpfs.invalid'),
                'message' => $ok ? '服务目录已初始化' : '服务目录初始化失败',
                'data' => ['results' => $results, 'tmpfs' => \Streaming\Infrastructure\TmpfsManager::detect($this->config)],
            ], $ok ? 200 : 422);
            return;
        }
        if ($method === 'POST' && $path === '/api/v1/system/tmpfs/cleanup') {
            $body = $this->jsonBody();
            $mount = trim((string)($body['mount'] ?? ''));
            $activeIds = [];
            foreach ($this->store->listChannels() as $channelRow) {
                $cid = (string)($channelRow['channel_id'] ?? '');
                if ($cid !== '') {
                    $activeIds[] = $cid;
                }
            }
            foreach (\Streaming\Kernel\ChannelName::tvlistFiles($this->tvlistDir()) as $tvFile) {
                $activeIds[] = \Streaming\Kernel\ChannelId::derive(basename($tvFile, '.tvlist'), static fn (string $c): bool => false);
            }
            $res = \Streaming\Infrastructure\TmpfsManager::cleanupUnreferenced($this->config, array_values(array_unique($activeIds)), $mount);
            $this->json(['ok' => true, 'data' => $res]);
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/system/settings') {
            $this->respondControl($this->forward('settings.save', $this->jsonBody()));
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/system/capabilities/refresh') {
            $this->refreshCapabilities();
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/system/token/rotate') {
            $this->rotateApiToken();
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/channels') {
            $this->respondChannelList(false);
            return;
        }

        // T4-85：快速创建频道（5 项载荷，其余补默认；与高级配置共用校验/计划预演/预检/原子保存）。
        if ($method === 'POST' && $path === '/api/v1/channels') {
            $this->handleQuickCreate();
            return;
        }

        // T4-85：编辑时快速修改基础字段（输入地址/编码配置/描述），不重置高级配置，需 if_digest。
        if (preg_match('#^/api/v1/channels/([^/]+)/basic$#', $path, $m) === 1) {
            if ($method !== 'PATCH') {
                throw new HttpError(405, '请使用 PATCH');
            }
            $this->handleBasicPatch($this->safeName(rawurldecode($m[1])));
            return;
        }

        // T4-31/32：按当前占用集合派生频道 ID（向导「重新生成」与自动填充用，规则只在服务端）。
        if ($method === 'GET' && $path === '/api/v1/channels/id/suggest') {
            $name = (string)($_GET['channel'] ?? '');
            if ($name === '') {
                throw new HttpError(422, '缺少频道名');
            }
            $name = $this->safeName($name);
            $id = \Streaming\Kernel\ChannelIdResolver::suggest($this->store, $this->tvlistDir(), $name);
            $this->json(['ok' => true, 'data' => ['channel_id' => $id]]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/events') {
            $limit = (int)($_GET['limit'] ?? 50);
            $this->json(['ok' => true, 'data' => ['events' => $this->store->listEvents(null, $limit)]]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/profiles') {
            $this->json(['ok' => true, 'data' => $this->profilesData()]);
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/profiles') {
            $body = $this->jsonBody();
            $this->respondControl($this->forward('profile.create', $body));
            return;
        }

        if (preg_match('#^/api/v1/profiles/([^/]+)/versions$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $this->respondControl($this->forward('profile.version', array_merge($this->jsonBody(), ['name' => rawurldecode($m[1])])));
            return;
        }

        if (preg_match('#^/api/v1/profiles/([^/]+)/assign$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $this->respondControl($this->forward('profile.assign', array_merge($this->jsonBody(), ['name' => rawurldecode($m[1])])));
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/tools') {
            // 工具路径与检测在 Web 层完成：不依赖守护进程，保存路径后立即反映。
            $tools = \Streaming\Kernel\App::streamTools($this->config);
            $this->json(['ok' => true, 'data' => ['tools' => $tools->status(), 'items' => $tools->describe()]]);
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/tools/probe') {
            $this->respondControl($this->forward('tools.probe', ['target' => (string)($this->jsonBody()['target'] ?? '')]));
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/tools/capture') {
            $body = $this->jsonBody();
            $this->respondControl($this->forward('tools.capture', [
                'iface' => (string)($body['iface'] ?? ''),
                'seconds' => (int)($body['seconds'] ?? 30),
            ]));
            return;
        }

        if (preg_match('#^/api/v1/profiles/([^/]+)$#', $path, $m) === 1) {
            if ($method !== 'DELETE') {
                throw new HttpError(405, '请使用 DELETE');
            }
            $payload = ['name' => rawurldecode($m[1])];
            if (isset($_GET['version'])) {
                $payload['version'] = (int)$_GET['version'];
            }
            $this->respondControl($this->forward('profile.delete', $payload));
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/services') {
            $this->json(['ok' => true, 'data' => $this->publishData()]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/publish') {
            $this->json(['ok' => true, 'data' => $this->publishData()]);
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/publish') {
            $this->respondControl($this->forward('publish.save', $this->jsonBody()));
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/publish/test') {
            $this->respondControl($this->forward('publish.test', $this->jsonBody()));
            return;
        }

        // T4-87：服务访问缺省路径与存储根映射设置（GET 带 channelId 返回示例 URL；PUT 带 if_digest）。
        if ($method === 'GET' && $path === '/api/v1/publish/settings') {
            $this->respondControl($this->forward('publish.settings', ['channelId' => (string)($_GET['channelId'] ?? '')]));
            return;
        }

        if ($method === 'PUT' && $path === '/api/v1/publish/settings') {
            $this->respondControl($this->forward('publish.settings.save', $this->jsonBody()));
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/publish/apply') {
            $this->respondControl($this->forward('publish.apply_mapping', []));
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/publish/path-check') {
            $this->respondControl($this->forward('publish.path_check', $this->jsonBody()));
            return;
        }

        if (preg_match('#^/api/v1/publish/([^/]+)/apply$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $this->respondControl($this->forward('publish.apply', ['id' => rawurldecode($m[1])]));
            return;
        }

        if (preg_match('#^/api/v1/publish/([^/]+)$#', $path, $m) === 1) {
            if ($method !== 'DELETE') {
                throw new HttpError(405, '请使用 DELETE');
            }
            $this->respondControl($this->forward('publish.delete', ['id' => rawurldecode($m[1])]));
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/overview') {
            $this->json(['ok' => true, 'data' => $this->dashboardData()]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/drivers') {
            $this->json(['ok' => true, 'data' => ['drivers' => $this->driversPayload()]]);
            return;
        }

        if (preg_match('#^/api/v1/schema/([^/]+)$#', $path, $m) === 1) {
            $this->json(['ok' => true, 'data' => $this->schemaPayload($this->safeName(rawurldecode($m[1])))]);
            return;
        }

        if (preg_match('#^/api/v1/channels/([^/]+)/validate$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $this->handleValidate($this->safeName(rawurldecode($m[1])));
            return;
        }

        if (preg_match('#^/api/v1/channels/([^/]+)/actions/(start|stop|restart|retry)$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $name = $this->safeName(rawurldecode($m[1]));
            // W58：retry 走 task.retry（可带 role），其余动作原样转发。
            $action = $m[2] === 'retry' ? 'task.retry' : $m[2];
            $body = $this->jsonBody();
            $payload = ['channel' => $name];
            if ($action === 'task.retry' && is_array($body) && isset($body['role']) && is_string($body['role']) && $body['role'] !== '') {
                $payload['role'] = $body['role'];
            }
            $this->respondControl($this->forward($action, $payload));
            return;
        }

        if (preg_match('#^/api/v1/channels/([^/]+)/quality-check$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $name = $this->safeName(rawurldecode($m[1]));
            $this->respondControl($this->forward('quality.check', ['channel' => $name]));
            return;
        }

        // 2026-12-25：频道详情/快速创建失败后的自动发布重试入口。
        if (preg_match('#^/api/v1/channels/([^/]+)/publish$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $name = $this->safeName(rawurldecode($m[1]));
            $this->respondControl($this->forward('publish.channel', ['channel' => $name]));
            return;
        }

        if (preg_match('#^/api/v1/channels/([^/]+)/config$#', $path, $m) === 1) {
            $name = $this->safeName(rawurldecode($m[1]));
            $this->handleConfigApi($method, $name);
            return;
        }

        // T4-77：运行输出（完整命令 / 完整输出 / 退出摘要）。日志文件位置只在这里的单次运行详情返回。
        if (preg_match('#^/api/v1/channels/([^/]+)/runs/([^/]+)/log$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                throw new HttpError(405, '请使用 GET');
            }
            $this->handleRunLog($this->safeName(rawurldecode($m[1])), rawurldecode($m[2]));
            return;
        }
        if (preg_match('#^/api/v1/channels/([^/]+)/runs/([^/]+)$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                throw new HttpError(405, '请使用 GET');
            }
            $name = $this->safeName(rawurldecode($m[1]));
            $run = $this->store->getRunForChannel($name, rawurldecode($m[2]));
            if ($run === null) {
                throw new HttpError(404, '运行记录不存在');
            }
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'run' => $this->runDetailFor($run)]]);
            return;
        }
        if (preg_match('#^/api/v1/channels/([^/]+)/exit-summary$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                throw new HttpError(405, '请使用 GET');
            }
            $name = $this->safeName(rawurldecode($m[1]));
            if (!$this->configInfo($name)['exists'] && $this->store->getChannel($name) === null) {
                throw new HttpError(404, "频道不存在: {$name}");
            }
            $this->json(['ok' => true, 'data' => $this->buildExitSummary($name)]);
            return;
        }

        if (preg_match('#^/api/v1/channels/([^/]+)/incidents$#', $path, $m) === 1 && $method === 'GET') {
            $name = $this->safeName(rawurldecode($m[1]));
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'incidents' => $this->store->listIncidents($name, 50)]]);
            return;
        }

        if (preg_match('#^/api/v1/incidents/([0-9]+)/download$#', $path, $m) === 1 && $method === 'GET') {
            $incident = $this->store->getIncident((int)$m[1]);
            if ($incident === null) {
                throw new HttpError(404, '故障快照不存在');
            }
            $this->downloadIncidentLog($incident);
            return;
        }

        if (preg_match('#^/api/v1/channels/([^/]+)/(plan|health|quality|events|runs|logs|previews|playlist|sources|outputs|service-summary|update-history)$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                throw new HttpError(405, '请使用 GET');
            }
            $name = $this->safeName(rawurldecode($m[1]));
            $this->handleChannelSubresource($name, $m[2]);
            return;
        }

        if (preg_match('#^/api/v1/channels/([^/]+)$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                throw new HttpError(405, '请使用 GET');
            }
            $name = $this->safeName(rawurldecode($m[1]));
            $payload = $this->channelPayload($name);
            // T4-98：每个输出返回 service_access 归属解析（followsDefault/inServiceRoot/prefix/root/rootType/exposed/url）。
            $publishMap = $this->publishMappingData($this->channelIdForName($name));
            $payload['publishExposure'] = $publishMap['exposure'][$name] ?? null;
            $payload['publish_settings'] = ['settings' => $publishMap['settings'], 'hasSettings' => $publishMap['hasSettings']];
            $payload['publish_state'] = $this->publishStateFor($name, is_array($payload['publishExposure']) ? $payload['publishExposure'] : null, (string)($payload['config']['publish_policy'] ?? 'auto'));
            $payload['publish'] = $payload['publish_state'];
            $this->json(['ok' => true, 'data' => $payload]);
            return;
        }

        throw new HttpError(404, '接口不存在');
    }

    /**
     * dry-run：解析 + 计划预演，不写入 tvlist。
     */
    private function handleValidate(string $name): void
    {
        $body = (string)file_get_contents('php://input');
        $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/json')) {
            $json = json_decode($body, true);
            if (!is_array($json)) {
                throw new HttpError(400, 'JSON 请求体无效');
            }
            $raw = (string)($json['raw'] ?? '');
        } else {
            $raw = $body;
        }
        if (trim($raw) === '') {
            throw new HttpError(422, '配置内容为空');
        }

        try {
            $result = $this->engine->planRaw($name, $raw, true);
        } catch (ConfigException $e) {
            $errors = [];
            foreach ($e->errors as $error) {
                $errors[] = ['field' => $error->field, 'message' => $error->message];
            }
            $this->json([
                'ok' => false,
                'code' => 'config.invalid',
                'message' => $e->getMessage(),
                'errors' => $errors,
            ], 422);
            return;
        } catch (\Throwable $e) {
            $this->json(['ok' => false, 'code' => \Streaming\Kernel\ErrorCodes::fromMessage($e->getMessage()), 'message' => $e->getMessage()], 422);
            return;
        }

        $this->json(['ok' => true, 'data' => [
            'channel' => $name,
            'digest' => $result['config']->digest,
            'type' => $result['config']->type,
            'enabled' => $result['config']->enabled(),
            'current_digest' => $this->configInfo($name)['digest'] ?? null,
            'diff' => $this->configDiff($name, $raw),
            'plan' => $this->planPayload($result),
        ]]);
    }

    /**
     * 409 冲突响应补充字段级 diff（表单值 vs 磁盘最新），供前端三列差异弹窗展示。
     *
     * @param array<string,mixed> $response
     * @return array<string,mixed>
     */
    private function enrichConfigConflict(string $name, string $raw, string $ifDigest, array $response): array
    {
        if (($response['code'] ?? '') === 'config.conflict') {
            $response['diff'] = $this->configDiff($name, $raw);
            $response['submitted_digest'] = $ifDigest;
        }
        return $response;
    }

    /**
     * 字段级 diff：磁盘当前 tvlist 与待保存 raw 的逐字段对比。
     * 只解析 #key value 行（tvlist 的规范格式），裸 URL 行归入 inputs[]。
     *
     * @return list<array{field:string,current:?string,next:?string,change:string}>
     */
    private function configDiff(string $name, string $raw): array
    {
        $current = $this->tvlistFields((string)($this->configInfo($name)['raw'] ?? ''));
        $next = $this->tvlistFields($raw);
        $diff = [];
        foreach ($next as $field => $value) {
            if (!array_key_exists($field, $current)) {
                $diff[] = ['field' => $field, 'current' => null, 'next' => $value, 'change' => 'added'];
            } elseif ($current[$field] !== $value) {
                $diff[] = ['field' => $field, 'current' => $current[$field], 'next' => $value, 'change' => 'modified'];
            }
        }
        foreach ($current as $field => $value) {
            if (!array_key_exists($field, $next)) {
                $diff[] = ['field' => $field, 'current' => $value, 'next' => null, 'change' => 'removed'];
            }
        }
        usort($diff, static fn (array $a, array $b): int => strcmp($a['field'], $b['field']));
        return $diff;
    }

    /**
     * @return array<string,string>
     */
    private function tvlistFields(string $raw): array
    {
        $fields = [];
        $bare = 0;
        foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '//')) {
                continue;
            }
            if (str_starts_with($trimmed, '#')) {
                $body = trim(substr($trimmed, 1));
                if ($body === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $body, 2) ?: [];
                $fields[trim($parts[0])] = isset($parts[1]) ? trim($parts[1]) : '';
                continue;
            }
            $fields['inputs.' . $bare++ . '.url'] = $trimmed;
        }
        return $fields;
    }

    private function handleConfigApi(string $method, string $name): void
    {
        if ($method === 'GET') {
            $info = $this->configInfo($name);
            if (!$info['exists']) {
                throw new HttpError(404, "配置不存在: {$name}");
            }
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'config' => $info]]);
            return;
        }

        if ($method === 'PUT') {
            $body = (string)file_get_contents('php://input');
            $raw = '';
            $ifDigest = '';
            $force = false;
            $channelId = '';
            $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            if (str_contains($contentType, 'application/json')) {
                $json = json_decode($body, true);
                if (!is_array($json)) {
                    throw new HttpError(400, 'JSON 请求体无效');
                }
                $raw = (string)($json['raw'] ?? '');
                $ifDigest = (string)($json[ApiKeys::IF_DIGEST] ?? '');
                $force = (bool)($json['force'] ?? false);
                $channelId = (string)($json['channel_id'] ?? '');
            } else {
                $raw = $body;
                $ifDigest = (string)($_SERVER[ApiKeys::HTTP_IF_DIGEST] ?? ($_GET[ApiKeys::IF_DIGEST] ?? ''));
                $force = (string)($_GET['force'] ?? '') === '1';
                $channelId = (string)($_GET['channel_id'] ?? '');
            }
            $response = $this->forward('config.save', [
                'channel' => $name,
                'raw' => $raw,
                ApiKeys::IF_DIGEST => $ifDigest,
                'force' => $force,
                'channel_id' => $channelId,
            ]);
            $this->respondControl($this->enrichConfigConflict($name, $raw, $ifDigest, $response));
            return;
        }

        if ($method === 'DELETE') {
            $this->respondControl($this->forward('config.delete', ['channel' => $name]));
            return;
        }

        throw new HttpError(405, '不支持的请求方法');
    }

    private function handleChannelSubresource(string $name, string $resource): void
    {
        if ($resource === 'plan') {
            if (!$this->configInfo($name)['exists']) {
                throw new HttpError(404, "配置不存在: {$name}");
            }
            try {
                $result = $this->engine->planChannel($name);
            } catch (\Throwable $e) {
                throw new HttpError(422, $e->getMessage());
            }
            $this->json(['ok' => true, 'data' => $this->planPayload($result)]);
            return;
        }

        if ($resource === 'health') {
            $window = (string)($_GET['window'] ?? '24h');
            $seconds = $this->windowSeconds($window);
            $this->json(['ok' => true, 'data' => [
                'channel' => $name,
                'window' => $window,
                'latest' => $this->store->latestHealth($name),
                'samples' => $this->store->healthSeries($name, time() - $seconds),
            ]]);
            return;
        }

        if ($resource === 'quality') {
            $window = (string)($_GET['window'] ?? '24h');
            $seconds = $this->windowSeconds($window);
            $samples = array_map(
                fn (array $row): array => $this->decodeQuality($row),
                $this->store->qualitySeries($name, time() - $seconds)
            );
            $this->json(['ok' => true, 'data' => [
                'channel' => $name,
                'window' => $window,
                'latest' => $this->decodeQuality($this->store->latestQuality($name)),
                'samples' => $samples,
            ]]);
            return;
        }

        if ($resource === 'runs') {
            $rawLimit = $_GET['limit'] ?? '50';
            $limit = filter_var($rawLimit, FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1) {
                throw new HttpError(400, 'limit 必须是正整数');
            }
            $limit = min(200, $limit);
            $runs = array_map(
                fn (array $run): array => $this->runSummaryFor($run),
                $this->store->listRuns($name, $limit)
            );
            $this->json(['ok' => true, 'data' => [
                'channel' => $name,
                'runs' => $runs,
                'retention' => $this->logRetentionInfo($name),
            ]]);
            return;
        }

        if ($resource === 'logs') {
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'logs' => $this->logsPayload($name)]]);
            return;
        }

        if ($resource === 'previews') {
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'previews' => $this->previewsPayload($name)]]);
            return;
        }

        if ($resource === 'playlist') {
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'playlist' => $this->playlistPayload($name)]]);
            return;
        }

        // T4-90：服务基本视图汇总（切片情况 / 缓存大小 / 更新情况）与更新历史分页/筛选。
        if ($resource === 'service-summary') {
            $info = $this->configInfo($name);
            $row = $this->store->getChannel($name);
            if (!$info['exists'] && $row === null) {
                throw new HttpError(404, "频道不存在: {$name}");
            }
            $data = $this->serviceSummaryFor($name, $info, $row ?? []);
            $this->json(['ok' => true, 'data' => $data + ['channel' => $name, 'time' => time()]]);
            return;
        }
        if ($resource === 'update-history') {
            $limit = (int)($_GET['limit'] ?? 50);
            $offset = (int)($_GET['offset'] ?? 0);
            $since = isset($_GET['since']) && $_GET['since'] !== '' ? (int)$_GET['since'] : null;
            $kind = isset($_GET['kind']) && is_string($_GET['kind']) && $_GET['kind'] !== '' ? trim((string)$_GET['kind']) : null;
            $items = $this->store->listUpdateHistory($name, $limit, $since, $kind, $offset);
            $stats = $this->store->updateHistoryStats($name);
            $this->json(['ok' => true, 'data' => [
                'channel' => $name,
                'items' => $items,
                'retainedSince' => $stats['retained_since'] ?? (time() - 86400),
                'total' => $stats['count'],
                'limit' => max(1, min(500, $limit)),
                'offset' => max(0, $offset),
            ]]);
            return;
        }

        if ($resource === 'sources') {
            $info = $this->configInfo($name);
            $info['name'] = $name;
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'sources' => $this->sourcesPayload($info)]]);
            return;
        }

        if ($resource === 'outputs') {
            $info = $this->configInfo($name);
            $this->json(['ok' => true, 'data' => ['channel' => $name, 'outputs' => $this->outputsPayload($name, $info)]]);
            return;
        }

        $limit = (int)($_GET['limit'] ?? 50);
        $this->json(['ok' => true, 'data' => ['channel' => $name, 'events' => $this->store->listEvents($name, $limit)]]);
    }

    /**
     * @return array<string,mixed>
     */
    private function channelPayload(string $name): array
    {
        $row = $this->store->getChannel($name);
        $info = $this->configInfo($name);
        if ($row === null && !$info['exists']) {
            throw new HttpError(404, "频道不存在: {$name}");
        }
        if ($row === null) {
            $row = [
                'name' => $name,
                'type' => $info['type'],
                'digest' => $info['digest'] ?? '',
                'enabled' => $info['enabled'] ? 1 : 0,
                'desired_state' => $info['enabled'] ? 'on' : 'off',
                'observed_state' => 'STOPPED',
                'channel_id' => '',
                'updated_at' => 0,
            ];
            foreach ($this->collectChannels() as $candidate) {
                if ((string)($candidate['name'] ?? '') === $name) {
                    $row['channel_id'] = (string)($candidate['channel_id'] ?? '');
                    break;
                }
            }
        }

        $plan = null;
        $planError = null;
        if ($info['exists']) {
            try {
                $plan = $this->planPayload($this->engine->planChannel($name));
            } catch (\Throwable $e) {
                $planError = $e->getMessage();
            }
        }

        // T6-02：管理台打开按需频道的详情（读取播放摘要/输出目录）也算一次请求；
        // 常驻频道不写活动时间，保持原有行为不变。
        if (($row['desired_state'] ?? 'off') === 'on' && (bool)($info['lifecycle']['on_demand'] ?? false)) {
            $now = time();
            $this->store->touchActivity($name, $now);
            $row['last_activity_at'] = $now;
        }
        $lifecycleInfo = is_array($info['lifecycle'] ?? null) ? $info['lifecycle'] : [];

        return [
            'channel' => $row,
            'config' => $info,
            'description' => (string)($info['description'] ?? ''),
            'service_summary' => $this->serviceSummaryFor($name, $info, $row),
            'update_history' => $this->store->listUpdateHistory($name, 10),
            'lifecycle' => self::lifecycleStateFor(
                $row,
                (bool)($lifecycleInfo['on_demand'] ?? false),
                (int)($lifecycleInfo['idle_timeout'] ?? \Streaming\Kernel\Lifecycle::DEFAULT_IDLE_TIMEOUT),
                time()
            ),
            'tasks' => $this->store->listTasks($name),
            'health' => [
                'latest' => $this->store->latestHealth($name),
                'samples' => $this->store->healthSeries($name, time() - 86400),
            ],
            'quality' => [
                'latest' => $this->decodeQuality($this->store->latestQuality($name)),
                'samples' => array_map(
                    fn (array $sample): array => $this->decodeQuality($sample),
                    $this->store->qualitySeries($name, time() - 86400)
                ),
            ],
            'events' => $this->store->listEvents($name, 50),
            'runs' => array_map(
                fn (array $run): array => $this->runSummaryFor($run),
                $this->store->listRuns($name, 50)
            ),
            'sources' => $this->sourcesPayload(['name' => $name] + $info),
            'outputs' => $this->outputsPayload($name, $info),
            'logs' => $this->logsPayload($name),
            'previews' => $this->previewsPayload($name),
            'playlist' => $this->playlistPayload($name),
            'quality_eval' => $this->qualitySummary($this->latestQualityTask($name)),
            'quality_metric_samples' => array_values(array_filter(
                $this->store->healthSeries($name, time() - 86400),
                static fn (array $sample): bool => ($sample['metric'] ?? null) !== null
            )),
            'quality_aggregates' => $this->store->healthAggregates($name, 60, time() - 86400),
            'incidents' => $this->store->listIncidents($name, 20),
            'plan' => $plan,
            'plan_error' => $planError,
        ];
    }

    /**
     * T6-02 频道详情里的按需状态：是否按需、空闲超时、最近活动与剩余空闲秒数。
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function lifecycleStateFor(array $row, bool $onDemand, int $idleTimeout, int $now): array
    {
        $timeout = $idleTimeout > 0 ? $idleTimeout : \Streaming\Kernel\Lifecycle::DEFAULT_IDLE_TIMEOUT;
        $last = (int)($row['last_activity_at'] ?? 0);
        return [
            'on_demand' => $onDemand,
            'state' => strtoupper((string)($row['observed_state'] ?? 'STOPPED')),
            'idle_timeout' => $timeout,
            'warmup' => \Streaming\Kernel\Lifecycle::WARMUP_SECONDS,
            'last_activity_at' => $last,
            'idle_since' => (int)($row['idle_since'] ?? 0) ?: null,
            'idle_remaining' => $onDemand ? ($last > 0 ? max(0, $last + $timeout - $now) : 0) : null,
        ];
    }

    /**
     * @return array{channels:list<array<string,mixed>>}
     */
    private function channelListData(): array
    {
        $quality = $this->store->latestQualityByChannel();
        $publishMapping = $this->publishMappingData();
        $channels = [];
        foreach ($this->collectChannels() as $row) {
            $name = (string)$row['name'];
            $info = $this->configInfo($name);
            $summary = $this->summary($row, $info);
            $summary['quality'] = $this->qualitySummary($quality[$name] ?? null);
            // T4-89/T4-90：列表简单列（最近更新、缓存大小）与高级列（描述、重启次数、运行时长、最近事件、码率）。
            $tasks = $this->store->listTasks($name);
            $service = $this->serviceSummaryFor($name, $info, $row, $tasks);
            $summary['description'] = (string)($info['description'] ?? '');
            $summary['recent_update'] = $service['update'];
            $summary['cache'] = $service['cache'];
            $summary['slices'] = $service['slices'];
            $summary['uptime_seconds'] = $this->channelUptime($tasks);
            $restarts = 0;
            foreach ($tasks as $task) {
                $restarts += (int)($task['attempts'] ?? 0);
            }
            $summary['restarts'] = $restarts;
            $lastEvent = $this->store->listEvents($name, 1);
            $summary['last_event'] = $lastEvent[0] ?? null;
            $latestHealth = $this->store->latestHealth($name);
            $summary['bitrate_kbps'] = is_array($latestHealth) ? ($latestHealth['bitrate_kbps'] ?? null) : null;
            // T4-87：输出目录不在任何映射根下时标注「自定义输出目录，未通过服务访问提供」。
            $exp = $publishMapping['exposure'][$name] ?? null;
            $summary['publish_custom'] = is_array($exp) ? (bool)($exp['custom'] ?? false) : false;
            $summary['publish_urls'] = is_array($exp) ? (array)($exp['urls'] ?? []) : [];
            $summary['publish'] = $this->publishStateFor($name, is_array($exp) ? $exp : null, (string)($info['publish_policy'] ?? 'auto'));
            $channels[] = $summary;
        }
        return ['channels' => $channels, 'publishMapping' => $publishMapping];
    }

    /**
     * T4-90：频道服务基本视图数据（切片情况 / 缓存大小 / 更新情况）。
     *
     * @param array<string,mixed> $info
     * @param array<string,mixed>|null $row
     * @param list<array<string,mixed>>|null $tasks
     * @return array<string,mixed>
     */
    private function serviceSummaryFor(string $name, array $info, ?array $row = null, ?array $tasks = null): array
    {
        $row ??= $this->store->getChannel($name) ?? [];
        $tasks ??= $this->store->listTasks($name);
        $mainTask = null;
        foreach ($tasks as $task) {
            if ((string)($task['role'] ?? '') === 'main') {
                $mainTask = $task;
                break;
            }
        }
        if ($mainTask === null && $tasks !== []) {
            $mainTask = $tasks[0];
        }
        $configData = [];
        if ((string)($info['raw'] ?? '') !== '') {
            try {
                $configData = (new \Streaming\Kernel\ConfigLoader())->loadString((string)$info['raw'], $name)->data;
            } catch (\Throwable $e) {
                $configData = [];
            }
        }
        return \Streaming\Kernel\StreamSummary::build(
            $configData,
            $mainTask,
            (string)($row['observed_state'] ?? 'STOPPED'),
            (int)($row['storage_paused'] ?? 0) === 1
        );
    }

    /**
     * @param list<array<string,mixed>> $tasks
     */
    private function channelUptime(array $tasks): ?int
    {
        $best = null;
        foreach ($tasks as $task) {
            if (!in_array(strtoupper((string)($task['state'] ?? '')), ['RUNNING', 'STARTING', 'DEGRADED'], true)) {
                continue;
            }
            $run = $this->store->latestRun((string)($task['id'] ?? ''));
            $started = (int)($run['started_at'] ?? 0);
            if ($started > 0) {
                $up = max(0, time() - $started);
                $best = $best === null ? $up : max($best, $up);
            }
        }
        return $best;
    }

    /**
     * T4-85：快速创建频道（5 项载荷）；其余全部补默认生成标准 tvlist。
     */
    private function handleQuickCreate(): void
    {
        $body = $this->jsonBody();
        if (!is_array($body)) {
            throw new HttpError(400, 'JSON 请求体无效');
        }
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') {
            throw new HttpError(422, '频道名必填');
        }
        $name = $this->safeName($name);
        if (is_file($this->tvlistPath($name)) || $this->store->getChannel($name) !== null) {
            throw new HttpError(422, '频道名已存在');
        }
        $inputs = is_array($body['inputs'] ?? null) ? $body['inputs'] : [];
        $url = '';
        if (isset($inputs[0]) && is_array($inputs[0]) && isset($inputs[0]['url'])) {
            $url = trim((string)$inputs[0]['url']);
        }
        if ($url === '') {
            $url = trim((string)($body['inputUrl'] ?? ($body['url'] ?? '')));
        }
        if ($url === '') {
            throw new HttpError(422, '输入地址必填');
        }
        if (preg_match('/\s/', $url) === 1) {
            throw new HttpError(422, '输入地址不能包含空白字符');
        }
        $description = str_replace(["\r", "\n"], ' ', trim((string)($body['description'] ?? '')));
        if ($description !== '') {
            $len = function_exists('mb_strlen') ? mb_strlen($description) : strlen($description);
            if ($len > 200) {
                throw new HttpError(422, '描述不能超过 200 字');
            }
        }
        $profile = trim((string)($body['profile'] ?? ''));
        if ($profile === '') {
            $profile = $this->quickDefaultProfile();
        }
        $requestedId = strtolower(trim((string)($body['channel_id'] ?? '')));
        $pathId = \Streaming\Kernel\ChannelId::isValid($requestedId)
            ? $requestedId
            : \Streaming\Kernel\ChannelIdResolver::suggest($this->store, $this->tvlistDir(), $name);
        $mediaRoot = rtrim((string)($this->config['paths']['media'] ?? ''), '/\\');
        $outDir = $mediaRoot !== '' ? $mediaRoot . '/hls/' . $pathId : '';
        // T4-80/T4-81：新配置默认输出存储——检测到可用内存盘时 memory（推荐，deleteThreshold 1），否则 disk。
        $storageModeRequest = strtolower(trim((string)($body['storageMode'] ?? '')));
        $defaultTmpfs = \Streaming\Infrastructure\TmpfsManager::defaultChoice($this->config, $pathId);
        $useMemory = false;
        if ($storageModeRequest === 'disk') {
            $useMemory = false;
        } elseif ($storageModeRequest === 'memory') {
            $useMemory = true;
        } else {
            $useMemory = $defaultTmpfs['mount'] !== null;
        }
        // T4-87：缺省路径设置了显式存储根时，新频道默认输出目录 = <root>/<channel_id>（落在内存盘则仍为内存输出）。
        if ($storageModeRequest === '') {
            $pubRegistry = new \Streaming\Kernel\PublishRegistry(rtrim((string)($this->config['paths']['config'] ?? ''), '/\\') . '/publish.json');
            $pubSettings = \Streaming\Kernel\PublishSettings::resolve($pubRegistry->settings());
            if ($pubSettings['root'] !== 'auto') {
                $pubDefault = \Streaming\Kernel\PublishMapping::defaultOutputForChannel($this->config, $pubSettings, $pathId);
                if ($pubDefault['mode'] === 'memory') {
                    $useMemory = true;
                    $defaultTmpfs['mount'] = $pubDefault['mount'] !== '' ? $pubDefault['mount'] : ($defaultTmpfs['mount'] ?? null);
                    $defaultTmpfs['root'] = $pubDefault['root'];
                    if ((int)($defaultTmpfs['quota'] ?? 0) <= 0) {
                        $defaultTmpfs['quota'] = 1073741824;
                    }
                } else {
                    $useMemory = false;
                    $outDir = $pubDefault['path'];
                }
            }
        }
        $lines = ['#type transcode', '#enabled true'];
        if ($description !== '') {
            $lines[] = '#description ' . $description;
        }
        $lines[] = '#inputs.0.url ' . $url;
        $lines[] = '#outputs.0.name hls';
        $lines[] = '#outputs.0.type hls';
        $lines[] = '#outputs.0.profile ' . $profile;
        // T4-98：默认输出目录跟随服务访问缺省根（follow 不写死 path/storage.root）；storageMode=disk 可强制独立磁盘目录。
        if ($storageModeRequest === 'disk') {
            $lines[] = '#outputs.0.pathMode custom';
            $lines[] = '#outputs.0.storage.mode disk';
            if ($outDir !== '') {
                $lines[] = '#outputs.0.path ' . $outDir;
            }
            $lines[] = '#outputs.0.deleteThreshold 3';
        } else {
            $pubRegistry = new \Streaming\Kernel\PublishRegistry(rtrim((string)($this->config['paths']['config'] ?? ''), '/\\') . '/publish.json');
            $follow = \Streaming\Kernel\PublishSettings::followTarget(
                ['paths' => $this->config['paths'] ?? [], 'storage' => (array)($this->config['storage'] ?? [])],
                $pubRegistry->settings(),
                $pathId
            );
            $lines[] = '#outputs.0.pathMode follow';
            if ($follow['mode'] === 'memory') {
                $lines[] = '#outputs.0.storage.mode memory';
                $quota = (int)($defaultTmpfs['quota'] ?? 0) > 0 ? (int)$defaultTmpfs['quota'] : 1073741824;
                $lines[] = '#storage.maxBytes ' . max(1, $quota);
                $lines[] = '#storage.maxAge 10m';
                $lines[] = '#outputs.0.deleteThreshold 1';
            } else {
                $lines[] = '#outputs.0.storage.mode disk';
                $lines[] = '#outputs.0.deleteThreshold 3';
            }
        }
        $lines[] = '#outputs.0.segment 10';
        $lines[] = '#outputs.0.list 6';
        $lines[] = '#hls.initTime 1s';
        $raw = implode("\n", $lines) . "\n";
        try {
            $this->engine->planRaw($name, $raw, true, $pathId);
        } catch (ConfigException $e) {
            $errors = [];
            foreach ($e->errors as $error) {
                $errors[] = ['field' => $error->field, 'message' => $error->message];
            }
            $this->json(['ok' => false, 'code' => 'config.invalid', 'message' => $e->getMessage(), 'errors' => $errors], 422);
            return;
        } catch (\Streaming\Kernel\PreflightException $e) {
            $errors = [];
            foreach ((array)$e->results as $result) {
                if (is_array($result) && empty($result['ok'])) {
                    $errors[] = [
                        'field' => (string)($result['check'] ?? ''),
                        'message' => (string)($result['message'] ?? '预检失败'),
                    ];
                }
            }
            $this->json([
                'ok' => false,
                'code' => 'preflight.failed',
                'message' => '预检失败，未创建频道；请检查输入地址或输出目录，或进入高级配置',
                'errors' => $errors,
            ], 422);
            return;
        } catch (\Throwable $e) {
            $this->json([
                'ok' => false,
                'code' => \Streaming\Kernel\ErrorCodes::fromMessage($e->getMessage()),
                'message' => $e->getMessage(),
            ], 422);
            return;
        }
        $response = $this->forward('config.save', [
            'channel' => $name,
            'raw' => $raw,
            ApiKeys::IF_DIGEST => '',
            'force' => false,
            'channel_id' => $requestedId,
        ]);
        if (($response['ok'] ?? false) === true && is_array($response['data'] ?? null)) {
            // T4-85：快速创建返回频道摘要（channel_id / description / digest）。
            $response['data']['description'] = $description;
        }
        $this->respondControl($response);
    }

    /**
     * T4-85：快速修改基础字段（输入地址/编码配置/描述）；只改基础字段，其余行原样保留；必须带正确 if_digest。
     */
    private function handleBasicPatch(string $name): void
    {
        $info = $this->configInfo($name);
        if (!$info['exists']) {
            throw new HttpError(404, "配置不存在: {$name}");
        }
        $body = $this->jsonBody();
        $ifDigest = trim((string)($body[ApiKeys::IF_DIGEST] ?? ''));
        $current = (string)($info['digest'] ?? '');
        if ($ifDigest === '' || $current === '' || !hash_equals($current, $ifDigest)) {
            throw new HttpError(409, '配置已被外部修改，请刷新后再保存');
        }
        $raw = (string)$info['raw'];
        $changes = [];
        if (array_key_exists('inputUrl', $body)) {
            $url = trim((string)$body['inputUrl']);
            if ($url === '' || preg_match('/\s/', $url) === 1) {
                throw new HttpError(422, '输入地址不能为空且不能包含空白字符');
            }
            $changes['inputUrl'] = $url;
        }
        if (array_key_exists('profile', $body)) {
            $profile = trim((string)$body['profile']);
            if ($profile === '') {
                throw new HttpError(422, '编码配置不能为空');
            }
            $changes['profile'] = $profile;
        }
        if (array_key_exists('description', $body)) {
            $description = str_replace(["\r", "\n"], ' ', trim((string)$body['description']));
            $len = function_exists('mb_strlen') ? mb_strlen($description) : strlen($description);
            if ($len > 200) {
                throw new HttpError(422, '描述不能超过 200 字');
            }
            $changes['description'] = $description;
        }
        if ($changes === []) {
            throw new HttpError(422, '没有可修改的字段');
        }
        $lines = preg_split('/\r\n|\n|\r/', $raw) ?: [];
        $replaceLine = static function (array $lines, string $prefix, string $newLine): array {
            foreach ($lines as $i => $line) {
                if (str_starts_with(trim($line), $prefix)) {
                    $lines[$i] = $newLine;
                    return [$lines, true];
                }
            }
            return [$lines, false];
        };
        if (isset($changes['inputUrl'])) {
            [$lines, $found] = $replaceLine($lines, '#inputs.0.url ', '#inputs.0.url ' . $changes['inputUrl']);
            if (!$found) {
                $replaced = false;
                foreach ($lines as $i => $line) {
                    $trimmed = trim($line);
                    if ($trimmed !== '' && !str_starts_with($trimmed, '#') && !str_starts_with($trimmed, '//')) {
                        $lines[$i] = $changes['inputUrl'];
                        $replaced = true;
                        break;
                    }
                }
                if (!$replaced) {
                    $lines[] = '#inputs.0.url ' . $changes['inputUrl'];
                }
            }
        }
        if (isset($changes['profile'])) {
            $profileIndex = 0;
            foreach ($lines as $line) {
                if (preg_match('/^#outputs\.(\d+)\.type\s+(hls|dash)\s*$/i', trim($line), $m) === 1) {
                    $profileIndex = (int)$m[1];
                    break;
                }
            }
            $prefix = '#outputs.' . $profileIndex . '.profile ';
            [$lines, $found] = $replaceLine($lines, $prefix, $prefix . $changes['profile']);
            if (!$found) {
                $lines[] = $prefix . $changes['profile'];
            }
        }
        if (isset($changes['description'])) {
            if ($changes['description'] === '') {
                $lines = array_values(array_filter($lines, static fn (string $line): bool => !str_starts_with(trim($line), '#description ')));
            } else {
                [$lines, $found] = $replaceLine($lines, '#description ', '#description ' . $changes['description']);
                if (!$found) {
                    array_splice($lines, 1, 0, ['#description ' . $changes['description']]);
                }
            }
        }
        $newRaw = implode("\n", $lines) . (str_ends_with($raw, "\n") ? "\n" : '');
        $response = $this->forward('config.save', [
            'channel' => $name,
            'raw' => $newRaw,
            ApiKeys::IF_DIGEST => $ifDigest,
            'force' => false,
            'channel_id' => '',
        ]);
        if (($response['ok'] ?? false) === true && is_array($response['data'] ?? null)) {
            $response['data']['description'] = $changes['description'] ?? (string)($this->configInfo($name)['description'] ?? '');
        }
        $this->respondControl($response);
    }

    /** 快速配置默认编码参数：优先 h264-720，其次 h264-360，否则第一个可用参数。 */
    private function quickDefaultProfile(): string
    {
        $names = [];
        try {
            $registry = new \Streaming\Infrastructure\ProfileRegistry((string)($this->config['paths']['encoding_params'] ?? ''));
            foreach ($registry->all() as $item) {
                $names[] = (string)($item['name'] ?? '');
            }
        } catch (\Throwable $e) {
            $names = [];
        }
        foreach (['h264-720', 'h264-360'] as $candidate) {
            if (in_array($candidate, $names, true)) {
                return $candidate;
            }
        }
        return $names[0] ?? 'h264-720';
    }

    /**
     * 任务质量字段 → 列表/详情展示用摘要。
     *
     * @param array<string,mixed>|null $task
     * @return array<string,mixed>|null
     */
    private function qualitySummary(?array $task): ?array
    {
        if ($task === null) {
            return null;
        }
        $state = (string)($task['quality_state'] ?? '');
        if ($state === '') {
            return null;
        }
        return [
            'state' => $state,
            'metric' => (string)($task['quality_metric'] ?? ''),
            'value' => $task['quality_value'] === null ? null : (float)$task['quality_value'],
            'threshold' => $task['quality_threshold'] === null ? null : (float)$task['quality_threshold'],
            'factor' => $task['quality_factor'] === null ? null : (float)$task['quality_factor'],
            'updated_at' => (int)($task['quality_updated_at'] ?? 0),
            'task' => (string)($task['id'] ?? ''),
        ];
    }

    /**
     * @return array{stats:array<string,int>,channels:list<array<string,mixed>>,events:list<array<string,mixed>>}
     */
    private function dashboardData(): array
    {
        $channels = $this->channelListData()['channels'];
        $stats = [
            'total' => count($channels),
            'running' => 0,
            'degraded' => 0,
            'failed' => 0,
            'stopped' => 0,
            'tasks_running' => 0,
            'tasks_total' => 0,
        ];
        foreach ($channels as $channel) {
            $key = View::stateKey((string)$channel['observed']);
            $stats[$key] = ($stats[$key] ?? 0) + 1;
        }
        $tasks = $this->store->listTasks();
        $stats['tasks_total'] = count($tasks);
        foreach ($tasks as $task) {
            if ((string)($task['state'] ?? '') === 'RUNNING') {
                $stats['tasks_running']++;
            }
        }

        $hostSeries = null;
        try {
            $hostSeries = \Streaming\Kernel\HostSeries::build(
                $this->store,
                \Streaming\Kernel\HostSeries::DEFAULT_RANGE,
                time(),
                \Streaming\Kernel\HostSeries::sampleSeconds($this->config)
            );
        } catch (\Throwable $e) {
            $hostSeries = null;
        }

        return [
            'stats' => $stats,
            'channels' => $channels,
            'events' => $this->store->listEvents(null, 20),
            'hostSeries' => $hostSeries,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    /** 轮换 API 访问令牌（T4-50b）：写 var/state/api-token.txt（0600），旧令牌立即失效。 */
    private function rotateApiToken(): void
    {
        $source = (string)($this->config['api']['token_source'] ?? '');
        if ($source === 'env') {
            $this->json(['ok' => false, 'message' => '当前令牌来自环境变量，请在环境变量中更新后重启服务'], 422);
            return;
        }
        $file = rtrim((string)($this->config['paths']['root'] ?? ''), '/\\') . '/var/state/api-token.txt';
        try {
            $token = \Streaming\Kernel\ApiToken::rotate($file);
        } catch (\Throwable $e) {
            error_log('[token] rotate failed: ' . $e->getMessage());
            $this->json(['ok' => false, 'message' => '令牌轮换失败，请检查数据目录权限'], 500);
            return;
        }
        $this->json(['ok' => true, 'data' => ['token' => $token, 'source' => 'file', 'note' => '旧令牌已失效，请更新调用方']]);
    }

    /** 转码能力重新检测（T4-19）：刷新探测缓存并返回最新统计。 */
    private function refreshCapabilities(): void
    {
        $cacheFile = rtrim((string)($this->config['paths']['root'] ?? ''), '/\\') . '/var/state/capabilities.json';
        try {
            $index = (new \Streaming\Kernel\CapabilityProbe(
                (string)($this->config['ffmpeg'] ?? 'ffmpeg'),
                $cacheFile
            ))->probe(true);
            $this->json(['ok' => true, 'data' => ['capabilities' => $index->summary()]]);
        } catch (\Throwable $e) {
            error_log('[capabilities] refresh failed: ' . $e->getMessage());
            $this->json(['ok' => false, 'message' => '重新检测失败，请稍后重试'], 500);
        }
    }

    /**
     * 「API 与集成」页面数据（BL-10，2026-12-30）：Key 列表只含可展示字段，绝不含哈希/明文。
     *
     * @return array<string,mixed>
     */
    private function apiPageData(): array
    {
        $keys = array_map(static fn (array $row): array => ApiKey::publicRow($row), $this->store->listApiKeys());
        $version = trim((string)@file_get_contents(dirname(__DIR__, 2) . '/VERSION'));
        return [
            'api_keys' => $keys,
            'limit' => ApiKey::MAX_KEYS,
            'active' => $this->store->countActiveApiKeys(),
            'scopes' => ApiKey::SCOPES,
            'api_token' => ['source' => (string)($this->config['api']['token_source'] ?? 'missing')],
            'app_version' => $version !== '' ? $version : '0.0.0',
            'http_port' => (int)($this->config['site']['port'] ?? 18100),
            'https_port' => 18443,
        ];
    }

    private function systemData(): array
    {
        $doctor = \Streaming\Kernel\DoctorReport::collect($this->config, $this->context, $this->store, $this->extensions);
        $taskPids = [];
        foreach ($this->store->listTasks() as $task) {
            if ((int)($task['pid'] ?? 0) > 0) {
                $taskPids[] = (int)$task['pid'];
            }
        }
        $orphans = \Streaming\Kernel\OrphanScanner::scan(
            (string)($this->config['paths']['root'] ?? ''),
            $taskPids,
            getmypid()
        );
        return [
            'state' => $this->store->healthCheck(),
            'capabilities' => $this->context->capabilities?->summary() ?? ['available' => false],
            'listen' => (string)($this->config['control']['listen'] ?? ''),
            'paths' => $this->config['paths'] ?? [],
            'runtime' => $this->config['runtime'] ?? [],
            'tools' => $doctor['tools'],
            'doctor' => $doctor,
            'orphans' => $orphans,
            'gpu' => \Streaming\Kernel\EncoderCatalog::vendors(
                $this->context->capabilities,
                \Streaming\Kernel\EncoderCatalog::deviceProbe(true)
            ),
            'api_token' => ['source' => (string)($this->config['api']['token_source'] ?? '')],
            // W70/T4-46：内存盘（tmpfs）使用率、可用频道数估算与阈值状态。
            'storage' => $this->storageOverview(),
            // T4-80：系统 tmpfs 探测（挂载点/容量/推荐/serviceRoot 初始化状态/占用）。
            'tmpfs' => \Streaming\Infrastructure\TmpfsManager::detect($this->config),
        ];
    }

    /**
     * W70/T4-46：按 tmpfs 挂载汇总频道存储——使用率、阈值状态、按配额估算的可用频道数。
     *
     * @return list<array<string,mixed>>
     */
    private function storageOverview(): array
    {
        $mounts = [];
        $loader = new \Streaming\Kernel\ConfigLoader();
        $files = \Streaming\Kernel\ChannelName::tvlistFiles($this->tvlistDir());
        sort($files);
        foreach ($files as $file) {
            try {
                $config = $loader->loadFile($file);
            } catch (\Throwable $e) {
                continue;
            }
            if (strtolower(trim((string)$config->get('storage.type', 'disk'))) !== 'tmpfs') {
                continue;
            }
            $maxBytes = (int)$config->get('storage.maxBytes', 0);
            $root = trim((string)$config->get('storage.root', ''));
            if ($root === '') {
                foreach ((array)$config->get('outputs', []) as $output) {
                    if (!is_array($output)) {
                        continue;
                    }
                    if (!in_array(strtolower((string)($output['type'] ?? '')), ['hls', 'dash', 'image2'], true)) {
                        continue;
                    }
                    $path = trim((string)($output['path'] ?? ''));
                    if ($path !== '') {
                        $root = $path;
                        break;
                    }
                }
            }
            if ($root === '') {
                $root = trim((string)($this->config['paths']['media'] ?? ''));
            }
            $usage = \Streaming\Infrastructure\StorageGuard::usage($root);
            $mountKey = \Streaming\Infrastructure\StorageGuard::mountPoint($root);
            if (!isset($mounts[$mountKey])) {
                $mounts[$mountKey] = [
                    'mount' => $mountKey,
                    'fstype' => \Streaming\Infrastructure\StorageGuard::fsType($root),
                    'total' => (int)($usage['total'] ?? 0),
                    'used' => (int)($usage['used'] ?? 0),
                    'free' => (int)($usage['free'] ?? 0),
                    'ratio' => (float)($usage['ratio'] ?? 0.0),
                    'channels' => 0,
                    'paused_channels' => 0,
                    'maxBytes' => $maxBytes,
                    'capacity' => 0,
                ];
            }
            $mounts[$mountKey]['channels']++;
            $mounts[$mountKey]['maxBytes'] = max((int)$mounts[$mountKey]['maxBytes'], $maxBytes);
            if ($maxBytes > 0) {
                $cap = \Streaming\Infrastructure\StorageGuard::capacity((int)$mounts[$mountKey]['total'], $maxBytes);
                $mounts[$mountKey]['capacity'] = (int)$mounts[$mountKey]['capacity'] === 0
                    ? $cap
                    : min((int)$mounts[$mountKey]['capacity'], $cap);
            }
            $row = $this->store->getChannel($config->name);
            if (is_array($row) && (int)($row['storage_paused'] ?? 0) === 1) {
                $mounts[$mountKey]['paused_channels']++;
            }
        }
        $result = [];
        foreach ($mounts as $row) {
            $row['level'] = \Streaming\Infrastructure\StorageGuard::level((float)$row['ratio']);
            $result[] = $row;
        }
        return $result;
    }

    /** 下载诊断包（T4-19）：doctor + 摘要 + 脱敏日志尾部，读后即删临时文件。 */
    private function downloadDiagnostics(): void
    {
        $doctor = \Streaming\Kernel\DoctorReport::collect($this->config, $this->context, $this->store, $this->extensions);
        $taskPids = [];
        foreach ($this->store->listTasks() as $task) {
            if ((int)($task['pid'] ?? 0) > 0) {
                $taskPids[] = (int)$task['pid'];
            }
        }
        $orphans = \Streaming\Kernel\OrphanScanner::scan(
            (string)($this->config['paths']['root'] ?? ''),
            $taskPids,
            getmypid()
        );
        $file = \Streaming\Kernel\DiagnosticsBundle::build($doctor, $orphans, $this->diagnosticLogs());
        $name = 'diagnostics-' . date('Ymd-His') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string)filesize($file));
        header('Cache-Control: no-store');
        readfile($file);
        @unlink($file);
    }

    /** @return array<string,string> 文件名 => 内容（诊断包内只保留纯文件名） */
    private function diagnosticLogs(): array
    {
        $logs = [];
        $dir = (string)($this->config['paths']['logs'] ?? '');
        if ($dir === '') {
            return $logs;
        }
        $kernel = rtrim($dir, '/\\') . '/kernel/transcoderd.log';
        if (is_file($kernel)) {
            $logs['transcoderd.log'] = (string)@file_get_contents($kernel);
        }
        $instances = glob(rtrim($dir, '/\\') . '/instances/*/*.log') ?: [];
        sort($instances);
        foreach (array_slice($instances, 0, 10) as $file) {
            $logs['instances_' . basename(dirname($file)) . '_' . basename($file)] = (string)@file_get_contents($file);
        }
        return $logs;
    }

    /**
     * @return array<string,mixed>
     */
    private function healthPayload(): array
    {
        $stats = ['total' => 0, 'running' => 0, 'degraded' => 0, 'failed' => 0, 'stopped' => 0];
        foreach ($this->collectChannels() as $row) {
            $stats['total']++;
            $key = View::stateKey((string)($row['observed_state'] ?? 'STOPPED'));
            $stats[$key] = ($stats[$key] ?? 0) + 1;
        }
        $state = $this->store->healthCheck();
        $lease = $state['lease'];
        $daemon = is_array($lease) && (int)($lease['expires_at'] ?? 0) > time();
        $status = ($state['integrity'] ?? '') === 'ok' ? 'ok' : 'degraded';
        $reason = match (true) {
            $status !== 'ok' => 'integrity_' . (string)($state['integrity'] ?? 'unknown'),
            !$daemon => 'daemon_offline',
            default => '',
        };
        return [
            'status' => $status,
            'reason' => $reason,
            'time' => time(),
            'daemon' => $daemon,
            'integrity' => $state['integrity'],
            'channels' => $stats,
        ] + ($this->extensions?->health() ?? []);
    }

    /**
     * 指标快照：频道/任务计数、每频道最新健康与质量、磁盘可用空间。
     *
     * @return array<string,mixed>
     */
    private function metricsPayload(): array
    {
        $health = $this->healthPayload();

        $tasks = $this->store->listTasks();
        $tasksRunning = 0;
        $tasksFailed = 0;
        foreach ($tasks as $task) {
            $state = strtoupper((string)($task['state'] ?? ''));
            if ($state === 'RUNNING') {
                $tasksRunning++;
            } elseif (in_array($state, ['FAILED', 'QUARANTINED'], true)) {
                $tasksFailed++;
            }
        }

        $details = [];
        foreach ($this->collectChannels() as $row) {
            $name = (string)$row['name'];
            $latestHealth = $this->store->latestHealth($name);
            $quality = $this->decodeQuality($this->store->latestQuality($name));
            $qualityFields = $this->qualitySummary($this->latestQualityTask($name));
            $details[] = [
                'name' => $name,
                'observed' => (string)($row['observed_state'] ?? 'STOPPED'),
                'desired' => (string)($row['desired_state'] ?? 'off'),
                'health' => $latestHealth === null ? null : [
                    'at' => (int)($latestHealth['at'] ?? 0),
                    'stall_ms' => (int)($latestHealth['stall_ms'] ?? 0),
                    'state' => (string)($latestHealth['state'] ?? ''),
                    'bitrate_kbps' => $latestHealth['bitrate_kbps'] === null ? null : (int)$latestHealth['bitrate_kbps'],
                ],
                'quality' => ($quality === null && $qualityFields === null) ? null : [
                    'at' => (int)($quality['at'] ?? ($qualityFields['updated_at'] ?? 0)),
                    'ok' => (bool)($quality['ok'] ?? (($qualityFields['state'] ?? 'ok') === 'ok')),
                    'detail' => (string)($quality['detail'] ?? ''),
                ] + ($qualityFields ?? []),
            ];
        }

        return [
            'time' => time(),
            'status' => $health['status'],
            'daemon' => $health['daemon'],
            'integrity' => $health['integrity'],
            'channels' => $health['channels'],
            'tasks' => ['total' => count($tasks), 'running' => $tasksRunning, 'failed' => $tasksFailed],
            'disk' => $this->diskMetrics(),
            'host' => (new \Streaming\Kernel\HostSampler())->sample(),
            'details' => $details,
        ];
    }

    /**
     * 频道下最近更新的质量任务。
     */
    private function latestQualityTask(string $channel): ?array
    {
        $best = null;
        foreach ($this->store->listTasks($channel) as $task) {
            if ((string)($task['quality_state'] ?? '') === '') {
                continue;
            }
            if ($best === null || (int)($task['quality_updated_at'] ?? 0) > (int)($best['quality_updated_at'] ?? 0)) {
                $best = $task;
            }
        }
        return $best;
    }

    /**
     * @return array<string,mixed>
     */
    private function monitorData(): array
    {
        // 历史曲线：按频道健康采样聚合出 stall / 码率序列，供监控页 sparkline 展示。
        // 本机无 host/网络/GPU 采集器，这几项显式标记不可用，不伪造数值。
        $series = ['stall' => [], 'bitrate' => [], 'channels' => []];
        $since = time() - 86400;
        foreach ($this->collectChannels() as $row) {
            $name = (string)$row['name'];
            $samples = $this->store->healthSeries($name, $since);
            $series['channels'][$name] = [
                'stall' => array_map(static fn (array $s): float => round(((int)($s['stall_ms'] ?? 0)) / 1000, 2), $samples),
                'bitrate' => array_map(static fn (array $s): int => (int)($s['bitrate_kbps'] ?? 0), $samples),
            ];
            foreach ($samples as $sample) {
                $series['stall'][] = round(((int)($sample['stall_ms'] ?? 0)) / 1000, 2);
                $series['bitrate'][] = (int)($sample['bitrate_kbps'] ?? 0);
            }
        }
        $qualityWindow = $this->qualityWindow();
        $qualitySeries = [];
        $qualityOverall = [];
        foreach ($this->collectChannels() as $row) {
            $name = (string)$row['name'];
            $aggregates = $this->store->healthAggregates($name, $qualityWindow['bucket'], time() - $qualityWindow['seconds']);
            $points = [];
            $lastBucket = null;
            foreach ($aggregates as $aggregate) {
                $bucketStart = (int)($aggregate['bucket_start'] ?? 0);
                // 断档：间隔超过 3 个桶就断开，不把前后点连起来。
                if ($lastBucket !== null && $bucketStart - $lastBucket > $qualityWindow['bucket'] * 3) {
                    $points[] = ['t' => $lastBucket + $qualityWindow['bucket'], 'gap' => true, 'avg' => null, 'max' => null];
                }
                $lastBucket = $bucketStart;
                $points[] = [
                    't' => $bucketStart,
                    'gap' => false,
                    'avg' => $aggregate['avg_factor'] === null ? null : round((float)$aggregate['avg_factor'], 2),
                    'max' => $aggregate['max_factor'] === null ? null : round((float)$aggregate['max_factor'], 2),
                    'samples' => (int)($aggregate['samples'] ?? 0),
                    'warn' => (int)($aggregate['warn_count'] ?? 0),
                    'bad' => (int)($aggregate['bad_count'] ?? 0),
                    'critical' => (int)($aggregate['critical_count'] ?? 0),
                ];
                if ($points[count($points) - 1]['max'] !== null) {
                    $qualityOverall[] = $points[count($points) - 1]['max'];
                }
            }
            $qualitySeries[$name] = $points;
        }
        return [
            'metrics' => $this->metricsPayload(),
            'alerts' => $this->alerts(),
            'events' => $this->store->listEvents(null, 12),
            'series' => $series,
            'quality' => [
                'window' => $qualityWindow['key'],
                'bucket' => $qualityWindow['bucket'],
                'channels' => $qualitySeries,
                'overall' => $qualityOverall,
            ],
            'sample_interval' => 10,
            'retention_hours' => 72,
        ];
    }

    /**
     * 质量历史窗口：24h 用 1m 桶，7d/30d/90d 用 1h 桶。
     *
     * @return array{key:string,seconds:int,bucket:int}
     */
    private function qualityWindow(): array
    {
        $key = (string)($_GET['window'] ?? '24h');
        $map = ['24h' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000];
        if (!isset($map[$key])) {
            $key = '24h';
        }
        return ['key' => $key, 'seconds' => $map[$key], 'bucket' => $map[$key] <= 86400 ? 60 : 3600];
    }

    /**
     * @return array<string,mixed>
     */
    private function diskMetrics(): array
    {
        $path = (string)($this->config['paths']['media'] ?? ($this->config['paths']['root'] ?? '.'));
        if ($path === '') {
            $path = '.';
        }
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if ($free === false || $total === false || $total <= 0) {
            return [
                'available' => false,
                'path' => $path,
                'free_bytes' => null,
                'total_bytes' => null,
                'used_percent' => null,
            ];
        }
        return [
            'available' => true,
            'path' => $path,
            'free_bytes' => (int)$free,
            'total_bytes' => (int)$total,
            'used_percent' => round((1 - $free / $total) * 100, 1),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function alerts(): array
    {
        return (new AlertEvaluator($this->store, $this->config))->evaluate();
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function collectChannels(): array
    {
        $byName = [];
        foreach ($this->store->listChannels() as $row) {
            $name = (string)$row['name'];
            if (!\Streaming\Kernel\ChannelName::isValid($name)) {
                continue; // 历史/手工非法频道名不进入列表与路径。
            }
            // 配置已删除/尚未同步的残留状态不在频道列表展示，历史仍保留在状态库。
            if (!is_file($this->tvlistPath($name))) {
                continue;
            }
            $byName[$name] = $row;
        }
        foreach (\Streaming\Kernel\ChannelName::tvlistFiles($this->tvlistDir()) as $file) {
            $name = basename($file, '.tvlist');
            if (isset($byName[$name])) {
                continue;
            }
            $info = $this->configInfo($name);
            $byName[$name] = [
                'name' => $name,
                'type' => $info['type'],
                'digest' => $info['digest'] ?? '',
                'enabled' => $info['enabled'] ? 1 : 0,
                'desired_state' => $info['enabled'] ? 'on' : 'off',
                'observed_state' => 'STOPPED',
                'updated_at' => 0,
            ];
        }
        ksort($byName);
        // 补齐频道 ID（历史数据或仅 tvlist 的频道）。
        $taken = [];
        foreach ($byName as $row) {
            $cid = (string)($row['channel_id'] ?? '');
            if ($cid !== '') {
                $taken[$cid] = true;
            }
        }
        foreach ($byName as $name => $row) {
            if ((string)($row['channel_id'] ?? '') === '') {
                $cid = \Streaming\Kernel\ChannelId::derive((string)$name, static fn (string $c): bool => isset($taken[$c]));
                $taken[$cid] = true;
                $byName[$name]['channel_id'] = $cid;
            }
        }
        return array_values($byName);
    }

    /** 频道展示/编辑用的权威 ID：状态库优先，缺失时按占用集合派生。 */
    private function channelIdForName(string $name): string
    {
        foreach ($this->collectChannels() as $row) {
            if ((string)($row['name'] ?? '') === $name) {
                $id = (string)($row['channel_id'] ?? '');
                if ($id !== '') {
                    return $id;
                }
            }
        }
        return \Streaming\Kernel\ChannelIdResolver::suggest($this->store, $this->tvlistDir(), $name);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function summary(array $row, array $info): array
    {
        $outputs = [];
        foreach ($info['outputs'] as $output) {
            if (!is_array($output)) {
                continue;
            }
            $outputs[] = [
                'name' => (string)($output['name'] ?? ''),
                'type' => (string)($output['type'] ?? ''),
                'profile' => (string)($output['profile'] ?? ''),
                'target' => (string)($output['path'] ?? ($output['url'] ?? '')),
            ];
        }
        $source = '';
        if (isset($info['inputs'][0]) && is_array($info['inputs'][0])) {
            $source = (string)($info['inputs'][0]['url'] ?? '');
        }

        return [
            'name' => (string)$row['name'],
            'channel_id' => (string)($row['channel_id'] ?? ''),
            'type' => (string)(($row['type'] ?? '') !== '' ? $row['type'] : $info['type']),
            'desired' => (string)($row['desired_state'] ?? 'off'),
            'observed' => (string)($row['observed_state'] ?? 'STOPPED'),
            'enabled' => (bool)($row['enabled'] ?? false),
            'digest' => (string)($row['digest'] ?? ($info['digest'] ?? '')),
            'source' => $source,
            'outputs' => $outputs,
            'description' => (string)($info['description'] ?? ''),
            'updated_at' => (int)($row['updated_at'] ?? 0),
        ];
    }

    /**
     * @return array{exists:bool,raw:string,digest:?string,type:string,enabled:bool,inputs:array,outputs:array,lifecycle:array{on_demand:bool,idle_timeout:int},error:?string}
     */
    private function configInfo(string $name): array
    {
        $path = $this->tvlistPath($name);
        if (!is_file($path)) {
            return [
                'exists' => false,
                'raw' => '',
                'digest' => null,
                'type' => '',
                'enabled' => false,
                'inputs' => [],
                'outputs' => [],
                'lifecycle' => ['on_demand' => false, 'idle_timeout' => \Streaming\Kernel\Lifecycle::DEFAULT_IDLE_TIMEOUT],
                'description' => '',
                'publish_policy' => 'auto',
                'error' => null,
            ];
        }

        $raw = (string)@file_get_contents($path);
        try {
            $config = (new ConfigLoader())->loadString($raw, $name, $path);
            $inputs = $config->get('inputs', []);
            $outputs = $config->get('outputs', []);
            return [
                'exists' => true,
                'raw' => $raw,
                'digest' => $config->digest,
                'type' => $config->type,
                'enabled' => $config->enabled(),
                'inputs' => is_array($inputs) ? $inputs : [],
                'outputs' => is_array($outputs) ? $outputs : [],
                'lifecycle' => [
                    'on_demand' => \Streaming\Kernel\Lifecycle::onDemand($config),
                    'idle_timeout' => \Streaming\Kernel\Lifecycle::idleTimeoutSeconds($config),
                ],
                'description' => (string)$config->get('description', ''),
                'publish_policy' => strtolower(trim((string)$config->get('publish.policy', 'auto'))) === 'none' ? 'none' : 'auto',
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'exists' => true,
                'raw' => $raw,
                'digest' => null,
                'type' => '',
                'enabled' => false,
                'inputs' => [],
                'outputs' => [],
                'lifecycle' => ['on_demand' => false, 'idle_timeout' => \Streaming\Kernel\Lifecycle::DEFAULT_IDLE_TIMEOUT],
                'description' => '',
                'publish_policy' => 'auto',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * 2026-12-25：频道发布状态（列表/详情/API 共用）。
     *
     * state: published / process_only / failed / applying / no_output / unpublished。
     *
     * @param array<string,mixed>|null $exposure
     * @return array<string,mixed>
     */
    private function publishStateFor(string $name, ?array $exposure, string $policy = 'auto'): array
    {
        $exposure = is_array($exposure) ? $exposure : [];
        $urls = array_values(array_filter((array)($exposure['urls'] ?? []), 'is_string'));
        $registry = new \Streaming\Kernel\PublishRegistry(
            rtrim((string)($this->config['paths']['config'] ?? ''), '/\\') . '/publish.json'
        );
        $mapping = $registry->mappingState();
        $mappingPending = ($mapping['pending'] ?? false) === true;
        $mappingError = trim((string)($mapping['error'] ?? ''));
        // finalizer 被 kill/致命错误时不会回写状态：超过 120s 仍 pending 视为失败，提示重试。
        $pendingAt = (int)($mapping['at'] ?? 0);
        if ($mappingPending && $pendingAt > 0 && time() - $pendingAt > 120) {
            $mappingPending = false;
            if ($mappingError === '') {
                $mappingError = '发布生效任务超时（可能已异常退出），请重试发布';
            }
        }
        $suppressed = !empty($registry->suppressedChannels()[$name]);
        $mappingApplied = ($mapping['applied'] ?? false) === true && !$mappingPending && $mappingError === '';
        $autoEntry = null;
        $manualEntries = [];
        foreach ($registry->all() as $candidate) {
            if ((string)($candidate['channel'] ?? '') !== $name) {
                continue;
            }
            if ((string)($candidate['mode'] ?? '') !== '' && (string)($candidate['mode'] ?? '') !== 'frampp-subpath') {
                continue;
            }
            if (!empty($candidate['auto_publish'])) {
                if ($autoEntry === null) {
                    $autoEntry = $candidate;
                }
            } else {
                $manualEntries[] = $candidate;
            }
        }
        $entry = $autoEntry ?? ($manualEntries[0] ?? null);
        if ($urls === [] && is_array($entry) && trim((string)($entry['url'] ?? '')) !== '') {
            $urls = [trim((string)$entry['url'])];
        }
        // 2026-12-25（QA）：以最近一次 apply/mapping 状态为准，失败原因是 mapping_state.error、
        // 入口 apply_state 或更新的失败事件；成功事件/应用成功会覆盖较早的失败事件。
        $failureId = 0;
        $failureReason = '';
        $successId = 0;
        foreach ($this->store->listEvents($name, 100) as $event) {
            $kind = (string)($event['kind'] ?? '');
            $id = (int)($event['id'] ?? 0);
            if ($kind === 'publish.auto_failed' || $kind === 'publish.apply_failed') {
                if ($id > $failureId) {
                    $failureId = $id;
                    $detail = trim((string)($event['detail'] ?? ''));
                    $reason = trim((string)($event['reason'] ?? ''));
                    $failureReason = preg_replace('/^code=[^\s]+\s*/', '', $detail !== '' ? $detail : $reason) ?? ($detail !== '' ? $detail : $reason);
                }
            } elseif ($kind === 'publish.auto_published' || $kind === 'publish.applied') {
                $successId = max($successId, $id);
            }
        }
        foreach ($this->store->listEvents('', 100) as $event) {
            $kind = (string)($event['kind'] ?? '');
            $id = (int)($event['id'] ?? 0);
            if ($kind === 'publish.apply_failed' || $kind === 'publish.mapping_failed') {
                if ($id > $failureId) {
                    $failureId = $id;
                    $detail = trim((string)($event['detail'] ?? ''));
                    $failureReason = preg_replace('/^code=[^\s]+\s*/', '', $detail) ?? $detail;
                }
            } elseif ($kind === 'publish.mapping_applied') {
                $successId = max($successId, $id);
            }
        }
        $entryFailed = is_array($entry) && (string)($entry['apply_state'] ?? '') === 'failed';
        $entryError = $entryFailed ? trim((string)($entry['apply_error'] ?? '')) : '';
        $eventFailed = $failureId > 0 && $failureId > $successId;
        // 入口失败状态若已被后续成功的全局 apply 覆盖（映射已应用、无更新失败），视为历史失败。
        if ($entryFailed && $mappingApplied && $failureId <= $successId) {
            $entryFailed = false;
        }
        $failure = $mappingError;
        if ($failure === '' && $entryFailed) {
            $failure = $entryError !== '' ? $entryError : '发布入口应用失败';
        }
        if ($failure === '' && $eventFailed) {
            $failure = $failureReason !== '' ? $failureReason : '发布失败';
        }
        $entryHints = is_array($entry) ? trim((string)($entry['apply_state'] ?? '')) : '';
        $base = [
            'policy' => $policy === 'none' ? 'none' : 'auto',
            'status' => 'unpublished',
            'reason' => '',
            'urls' => $urls,
            'url' => $urls[0] ?? '',
            'entryId' => is_array($entry) ? (string)($entry['id'] ?? '') : '',
            'entry_id' => is_array($entry) ? (string)($entry['id'] ?? '') : '',
            'mapping_applied' => $mappingApplied,
            'suppressed' => $suppressed,
        ];
        $failedState = static function (array $base, string $failure): array {
            return array_merge($base, [
                'status' => 'error',
                'reason' => $failure,
                'published' => false,
                'state' => 'failed',
                'label' => '未发布 · 发布失败',
                'hint' => '点击“重试发布”；若输出目录未暴露，请在高级配置改为跟随服务访问或映射根内目录',
                'error' => $failure,
                'retryable' => true,
            ]);
        };
        if ($policy === 'none' && $manualEntries === []) {
            // 2026-12-25（QA）：清理自动入口失败时不能隐藏失败状态（旧映射可能仍在）。
            $noneFailure = $mappingError;
            if ($noneFailure === '' && $entryFailed) {
                $noneFailure = $entryError !== '' ? $entryError : '发布入口清理失败';
            }
            if ($noneFailure !== '') {
                $result = $failedState($base, $noneFailure);
                $result['hint'] = '发布入口清理失败，旧映射可能仍在；请在服务访问页重试发布/清理或检查原因';
                return $result;
            }
            return $base + [
                'published' => false,
                'state' => 'process_only',
                'label' => '未发布（只处理，不发布）',
                'hint' => '仅处理，不发布；高级配置将发布策略改为自动发布后保存即可发布；也可在服务访问页手动发布',
                'error' => '',
                'retryable' => false,
            ];
        }
        if ($failure !== '') {
            $result = $failedState($base, $failure);
            if ($policy === 'none') {
                $result['hint'] = '手动发布入口应用失败；请在服务访问页重试发布或检查原因';
            }
            return $result;
        }
        if ($mappingPending || $entryHints === 'applying') {
            return array_merge($base, [
                'status' => 'publishing',
                'reason' => '',
                'published' => false,
                'state' => 'applying',
                'label' => '发布中',
                'hint' => '站点映射正在应用，稍后刷新查看；如长时间未生效可重试发布',
                'error' => '',
                'retryable' => true,
            ]);
        }
        if ($suppressed && $manualEntries === []) {
            // 2026-12-25（QA）：手动删除自动入口后不再把频道显示为已发布，提供重试/重建入口。
            return array_merge($base, [
                'status' => 'unpublished',
                'reason' => '',
                'published' => false,
                'state' => 'unpublished',
                'label' => '未发布',
                'hint' => '自动发布入口已删除；点击“重试发布”或重新保存频道即可重建入口',
                'error' => '',
                'retryable' => true,
            ]);
        }
        if ($policy === 'none') {
            if ($mappingApplied) {
                return array_merge($base, [
                    'status' => 'published',
                    'reason' => '',
                    'published' => true,
                    'state' => 'published',
                    'label' => '已发布（手动入口）',
                    'hint' => '频道发布策略为只处理，不发布；当前由服务访问页的手动发布入口对外提供',
                    'error' => '',
                    'retryable' => false,
                ]);
            }
            return $base + [
                'published' => false,
                'state' => 'process_only',
                'label' => '未发布（只处理，不发布）',
                'hint' => '仅处理，不发布；高级配置将发布策略改为自动发布后保存即可发布；也可在服务访问页手动发布',
                'error' => '',
                'retryable' => false,
            ];
        }
        if ($urls === []) {
            return array_merge($base, [
                'status' => 'unpublished',
                'reason' => '输出目录未通过服务访问暴露',
                'published' => false,
                'state' => 'no_output',
                'label' => '未发布',
                'hint' => '输出目录未通过服务访问暴露；高级配置改为跟随服务访问或映射根内目录后保存即可发布',
                'error' => '',
                'retryable' => false,
            ]);
        }
        if ($mappingApplied) {
            return array_merge($base, [
                'status' => 'published',
                'reason' => '',
                'published' => true,
                'state' => 'published',
                'label' => '已发布',
                'hint' => '',
                'error' => '',
                'retryable' => false,
            ]);
        }
        if (is_array($entry) || ($successId > 0 && $successId > $failureId)) {
            return array_merge($base, [
                'status' => 'publishing',
                'reason' => '',
                'published' => false,
                'state' => 'applying',
                'label' => '发布中',
                'hint' => '站点映射正在应用，稍后刷新查看；如长时间未生效可重试发布',
                'error' => '',
                'retryable' => true,
            ]);
        }
        return array_merge($base, [
            'status' => 'unpublished',
            'reason' => '',
            'published' => false,
            'state' => 'unpublished',
            'label' => '未发布',
            'hint' => '保存后自动发布；也可点击“发布”重试',
            'error' => '',
            'retryable' => true,
        ]);
    }

    /**
     * 驱动（插件）列表：来自 config/plugins.php 注册表与各插件 manifest。
     *
     * @return list<array<string,mixed>>
     */
    private function driversPayload(): array
    {
        $registry = PluginRegistry::fromFile((string)($this->config['paths']['config'] ?? '') . '/plugins.php');
        $drivers = [];
        foreach ($registry->all() as $type => $class) {
            try {
                $plugin = $registry->create($type);
                $manifest = $plugin->manifest();
                $drivers[] = [
                    'key' => $manifest->key,
                    'type' => $type,
                    'name' => $manifest->displayName,
                    'version' => $manifest->version,
                    'description' => $manifest->description,
                    'taskKinds' => $manifest->taskKinds,
                    'inputs' => $manifest->inputs,
                    'outputs' => $manifest->outputs,
                    'features' => $manifest->features,
                ];
            } catch (\Throwable $e) {
                $drivers[] = ['key' => $type, 'type' => $type, 'error' => $e->getMessage()];
            }
        }
        return $drivers;
    }

    /**
     * 驱动 Schema：字段（含类型/默认值/枚举/范围/分组/advanced）与默认值。
     *
     * @return array<string,mixed>
     */
    private function schemaPayload(string $driver): array
    {
        $registry = PluginRegistry::fromFile((string)($this->config['paths']['config'] ?? '') . '/plugins.php');
        try {
            $schema = $registry->create($driver)->schema();
        } catch (\Throwable $e) {
            throw new HttpError(404, "未知驱动: {$driver}");
        }
        $fields = [];
        foreach ($schema->fields as $field) {
            $fields[] = [
                'path' => $field->path,
                'type' => $field->type,
                'default' => $field->default,
                'required' => $field->required,
                'enum' => $field->enum,
                'min' => $field->min,
                'max' => $field->max,
                'pattern' => $field->pattern,
                'label' => $field->label,
                'group' => $field->group,
                'advanced' => $field->advanced,
                'description' => $field->description,
            ];
        }
        $groups = [];
        foreach ($fields as $field) {
            $groups[$field['group']][] = $field;
        }
        return [
            'driver' => $driver,
            'groups' => $groups,
            'fields' => $fields,
            'defaults' => $schema->defaults(),
        ];
    }

    /**
     * 服务访问页数据：优先使用 config/publish.json 中保存的入口；没有则从 tvlist 推导。
     * 每个入口都写入真实探针结果与状态，统计一律由状态汇总，不按频道运行状态推断。
     *
     * @return array<string,mixed>
     */
    private function publishData(): array
    {
        $registry = new \Streaming\Kernel\PublishRegistry(
            rtrim((string)($this->config['paths']['config'] ?? ''), '/\\') . '/publish.json'
        );
        $saved = $registry->all();
        if ($saved === []) {
            // 没有保存记录时退化为 tvlist 推导，同样逐条真实探测。
            return $this->servicesData() + ['channels' => $this->profileChannels(), 'publishSettings' => $this->publishMappingData()];
        }

        $probe = $this->publisher();
        $services = [];
        foreach ($saved as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entry['published'] = true;
            $services[] = $this->probeService($probe, $entry);
        }

        return ['services' => $services] + $this->serviceStats($services) + [
            'source' => 'publish.json',
            'channels' => $this->profileChannels(),
            'publishSettings' => $this->publishMappingData(),
        ];
    }

    /**
     * T4-87：服务访问映射数据（设置、摘要、各频道输出暴露情况与提示）。
     *
     * @return array<string,mixed>
     */
    private function publishMappingData(?string $channelId = null): array
    {
        $registry = new \Streaming\Kernel\PublishRegistry(
            rtrim((string)($this->config['paths']['config'] ?? ''), '/\\') . '/publish.json'
        );
        $settings = \Streaming\Kernel\PublishSettings::resolve($registry->settings());
        $loader = new ConfigLoader();
        $suppressedChannels = $registry->suppressedChannels();
        // 手动入口：抑制自动入口时仍应保留手动覆盖的曝光，不能把整个频道清空。
        $manualByChannel = [];
        foreach ($registry->all() as $entry) {
            if (!is_array($entry) || !empty($entry['auto_publish']) || (string)($entry['mode'] ?? '') !== 'frampp-subpath') {
                continue;
            }
            $manualByChannel[(string)($entry['channel'] ?? '')][] = $entry;
        }
        $exposure = [];
        $planChannels = [];
        foreach (\Streaming\Kernel\ChannelName::tvlistFiles((string)($this->config['paths']['tvlist'] ?? '')) as $file) {
            $name = basename($file, '.tvlist');
            try {
                $cfg = $loader->loadFile($file);
            } catch (\Throwable $e) {
                continue;
            }
            $cid = $this->publishChannelId($name);
            $planChannels[] = ['channel' => $name, 'channel_id' => $cid, 'data' => $cfg->data];
            $exposure[$name] = \Streaming\Kernel\PublishMapping::exposureForChannel($this->config, $settings, $cid, $cfg->data);
            // 2026-12-25（QA）：手动删除自动入口后该频道不再暴露，直到保存/重试重建。
            if (!empty($suppressedChannels[$name])
                && strtolower(trim((string)($cfg->data['publish']['policy'] ?? 'auto'))) !== 'none') {
                $exposure[$name]['suppressed'] = true;
                $manuals = $manualByChannel[$name] ?? [];
                if ($manuals === []) {
                    $exposure[$name]['urls'] = [];
                    $exposure[$name]['note'] = '自动发布入口已手动删除；保存频道或重试发布后重建';
                    foreach ((array)($exposure[$name]['outputs'] ?? []) as $oi => $expOut) {
                        if (is_array($expOut)) {
                            $exposure[$name]['outputs'][$oi]['urls'] = [];
                            $exposure[$name]['outputs'][$oi]['exposed'] = false;
                        }
                    }
                } else {
                    // 有手动入口：曝光改用/保留手动入口 URL，仅清理未被手动覆盖的输出。
                    $manualUrls = [];
                    $manualTargets = [];
                    foreach ($manuals as $m) {
                        $u = trim((string)($m['url'] ?? ''));
                        $tKey = rtrim((string)($m['target'] ?? ''), '/\\');
                        if ($u !== '') {
                            $manualUrls[] = $u;
                            $manualTargets[$tKey][] = $u;
                        }
                    }
                    $exposure[$name]['urls'] = array_values(array_unique($manualUrls));
                    $exposure[$name]['note'] = '自动发布入口已手动删除；当前由手动发布入口提供';
                    foreach ((array)($exposure[$name]['outputs'] ?? []) as $oi => $expOut) {
                        if (!is_array($expOut)) {
                            continue;
                        }
                        $t = rtrim((string)($expOut['target'] ?? ''), '/\\');
                        if (empty($manualTargets[$t])) {
                            $exposure[$name]['outputs'][$oi]['urls'] = [];
                            $exposure[$name]['outputs'][$oi]['exposed'] = false;
                        } else {
                            // 该输出由手动入口覆盖：per-output 与 service_access 都替换为手动 URL，避免显示未生效的自动 URL。
                            $manualOutputUrls = array_values(array_unique($manualTargets[$t]));
                            $exposure[$name]['outputs'][$oi]['urls'] = $manualOutputUrls;
                            $exposure[$name]['outputs'][$oi]['exposed'] = true;
                            if (is_array($exposure[$name]['outputs'][$oi]['service_access'] ?? null)) {
                                $exposure[$name]['outputs'][$oi]['service_access']['url'] = $manualOutputUrls[0];
                                $exposure[$name]['outputs'][$oi]['service_access']['exposed'] = true;
                            }
                        }
                    }
                }
            }
        }
        $mappingState = $registry->mappingState();
        $staticViews = ['enabled' => false, 'policy' => \Streaming\Kernel\PublishStaticViews::DEFAULT_POLICY, 'prefix' => $settings['defaultPath'], 'view_root' => \Streaming\Kernel\PublishStaticViews::viewRoot($this->config), 'views' => [], 'count' => 0, 'exceptions' => 0];
        try {
            $manualEntries = array_values(array_filter($registry->all(), static fn ($e): bool => is_array($e) && empty($e['auto_publish'])));
            $mappingEntries = \Streaming\Kernel\PublishMapping::mappingEntries($this->config, $settings, $planChannels, $registry->all(), $suppressedChannels);
            $staticSiteFile = (string)(\Streaming\Kernel\PublishLayout::effectivePublish($this->config)['site_fragment'] ?? '');
            $staticPlan = \Streaming\Kernel\PublishStaticViews::plan($this->config, $settings, array_merge($manualEntries, $mappingEntries), $staticSiteFile);
            $staticViews['enabled'] = ($staticPlan['view_root'] ?? '') !== '';
            $staticViews['views'] = array_keys($staticPlan['views']);
            $staticViews['count'] = count($staticPlan['views']);
            $staticViews['exceptions'] = count($staticPlan['exceptions']);
        } catch (\Throwable $e) {
            $staticViews['error'] = $e->getMessage();
        }
        return [
            'static' => $staticViews,
            'settings' => $settings,
            'digest' => \Streaming\Kernel\PublishSettings::digest($settings),
            'hasSettings' => $registry->hasSettings(),
            'published' => ($mappingState['applied'] ?? false) === true && ($mappingState['pending'] ?? false) !== true && trim((string)($mappingState['error'] ?? '')) === '',
            'mappingState' => $mappingState,
            'exposure' => $exposure,
            'tmpfs' => ['default' => \Streaming\Infrastructure\TmpfsManager::detect(['storage' => (array)($this->config['storage'] ?? [])])['default'] ?? null,
                'serviceRoot' => \Streaming\Infrastructure\TmpfsManager::settings(['storage' => (array)($this->config['storage'] ?? [])])['serviceRoot']],
            'examples' => ($channelId !== null && $channelId !== '') ? \Streaming\Kernel\PublishSettings::exampleUrls($settings, $channelId) : [],
        ];
    }

    /**
     * 发布入口探针（本机管理端口）。测试可通过 site.port 覆盖自带端。
     */
    private function publisher(): \Streaming\Kernel\PublishProbe
    {
        return new \Streaming\Kernel\PublishProbe('http://127.0.0.1:' . $this->managementPort());
    }

    /**
     * 补齐发布目标/切片时长，写入真实探针结果，并把探针状态映射为页面状态。
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private function probeService(\Streaming\Kernel\PublishProbe $probe, array $entry): array
    {
        $channel = (string)($entry['channel'] ?? '');
        $output = (string)($entry['output'] ?? '');
        if ((string)($entry['target'] ?? '') === '' || (string)($entry['segment'] ?? '') === '') {
            $targetInfo = $this->publishTargetInfo($channel, $output);
            if ((string)($entry['target'] ?? '') === '') {
                $entry['target'] = $targetInfo['target'];
            }
            if ((string)($entry['segment'] ?? '') === '') {
                $entry['segment'] = $targetInfo['segment'];
            }
        }
        // T4-45：探针地址必须与真实映射一致，URL 一律用 channel_id，不用可读名裸拼。
        // P1-5：旧 root-compat（/<id>/…）与 live-path（/live/<id>.m3u8）按兼容映射探针。
        // 2026-12-25：自动发布入口使用服务访问缺省路径（如 /afc1/playlist.m3u8），已有 path/url 时按存储值探测。
        $entryMode = (string)($entry['mode'] ?? '');
        if (in_array($entryMode, ['frampp-subpath', 'root-compat', 'live-path'], true)) {
            $channelId = $this->publishChannelId($channel, (string)($entry['channel_id'] ?? ''));
            if ($channelId !== '') {
                $entry['channel_id'] = $channelId;
                $dash = strtoupper((string)($entry['kind'] ?? 'HLS')) === 'DASH';
                $suffix = $dash ? 'manifest.mpd' : 'playlist.m3u8';
                $storedPath = trim((string)($entry['path'] ?? ''));
                $storedUrl = trim((string)($entry['url'] ?? ''));
                if ($entryMode === 'frampp-subpath' && $storedPath !== '' && str_starts_with($storedPath, '/') && !str_contains($storedPath, '..')) {
                    $entry['path'] = rtrim($storedPath, '/');
                    $entry['url'] = $storedUrl !== '' ? $storedUrl : $entry['path'] . '/' . $suffix;
                } else {
                    $base = $entryMode === 'root-compat' ? '/' . $channelId : '/live/' . $channelId;
                    $entry['path'] = $base;
                    $entry['url'] = $entryMode === 'live-path'
                        ? '/live/' . $channelId . ($dash ? '.mpd' : '.m3u8')
                        : $base . '/' . $suffix;
                }
            }
        }
        $result = $probe->probe($entry);
        $entry['probe'] = $result;
        $entry['status'] = match ($result['state']) {
            'valid' => 'active',
            'invalid' => 'error',
            default => 'disabled',
        };
        // 2026-12-25（QA）：已发布但频道默认停用尚未出流时，404 属预期（启动并产出切片后可访问），
        // 不计为发布失败/站点异常，避免自动发布成功后服务访问页立刻报 error。
        if ($entry['status'] === 'error'
            && (int)($result['http_status'] ?? 0) === 404
            && $channel !== '') {
            $row = $this->store->getChannel($channel);
            $desired = (string)($row['desired_state'] ?? '');
            $observed = (string)($row['observed_state'] ?? '');
            if ($row !== null && ($desired !== 'on' || !in_array($observed, ['RUNNING', 'DEGRADED'], true))) {
                $entry['status'] = 'disabled';
                $entry['note'] = '频道未启动；启动并产出切片后 URL 才可访问（非发布失败）';
            }
        }
        $entry['checked'] = (int)($result['probed_at'] ?? 0);
        return $entry;
    }

    /**
     * 发布用频道 ID：优先状态库里的 channel_id，非法时按规则派生。
     */
    private function publishChannelId(string $channel, string $given = ''): string
    {
        if (\Streaming\Kernel\ChannelId::isValid($given)) {
            return $given;
        }
        $row = $channel !== '' ? $this->store->getChannel($channel) : null;
        $stored = (string)($row['channel_id'] ?? '');
        if (\Streaming\Kernel\ChannelId::isValid($stored)) {
            return $stored;
        }
        $taken = [];
        foreach ($this->collectChannels() as $item) {
            $id = (string)($item['channel_id'] ?? '');
            if ($id !== '') {
                $taken[$id] = true;
            }
        }
        return $channel !== ''
            ? \Streaming\Kernel\ChannelId::derive($channel, static fn (string $candidate): bool => isset($taken[$candidate]))
            : '';
    }

    /**
     * 由入口状态汇总统计（total/active/ports/errors），避免与页面状态脱节。
     *
     * @param list<array<string,mixed>> $services
     * @return array{total:int,active:int,ports:int,errors:int}
     */
    private function serviceStats(array $services): array
    {
        $active = 0;
        $errors = 0;
        $ports = 0;
        foreach ($services as $service) {
            $status = (string)($service['status'] ?? 'disabled');
            if ($status === 'active') {
                $active++;
            }
            if ($status === 'error') {
                $errors++;
            }
            if ((string)($service['mode'] ?? '') === 'dedicated-port') {
                $ports++;
            }
        }
        return ['total' => count($services), 'active' => $active, 'ports' => $ports, 'errors' => $errors];
    }

    /**
     * 从 tvlist 输出解析发布目标与切片时长。
     *
     * @return array{target:string,segment:string,type:string}
     */
    private function publishTargetInfo(string $channel, string $outputName): array
    {
        $path = $this->tvlistPath($channel);
        if (!is_file($path)) {
            return ['target' => '', 'segment' => '', 'type' => ''];
        }
        try {
            $config = (new ConfigLoader())->loadFile($path);
        } catch (\Throwable $e) {
            return ['target' => '', 'segment' => '', 'type' => ''];
        }
        // P1-4a：follow 输出的目录由 publish settings 推导，不能只读显式 path/url。
        $appConfig = [
            'paths' => is_array($this->config['paths'] ?? null) ? $this->config['paths'] : [],
            'storage' => is_array($this->config['storage'] ?? null) ? $this->config['storage'] : [],
        ];
        $registry = new \Streaming\Kernel\PublishRegistry(
            rtrim((string)($this->config['paths']['config'] ?? ''), '/\\') . '/publish.json'
        );
        $settings = \Streaming\Kernel\PublishSettings::resolve($registry->settings());
        $channelId = $this->publishChannelId($channel, '');
        $info = \Streaming\Kernel\PublishMapping::targetInfo($appConfig, $settings, $channelId, $config->data, $outputName);
        return [
            'target' => (string)$info['target'],
            'segment' => (string)$info['segment'],
            'type' => (string)$info['type'],
        ];
    }

    /**
     * 管理端口（用于探针拼接本机地址）。
     */
    private function managementPort(): int
    {
        $env = (int)getenv('TVA_SITE_PORT');
        if ($env > 0) {
            return $env;
        }
        $sitePort = (int)($this->config['site']['port'] ?? 0);
        return $sitePort > 0 ? $sitePort : 18100;
    }

    /**
     * 编码参数页数据：复用 ProfileRegistry（config/encoding-params/<name>/vN.json），
     * 引用关系从 tvlist 的 #outputs.*.profile 归纳。只读，不写盘。
     *
     * @return array<string,mixed>
     */
    private function profilesData(): array
    {
        $registry = new \Streaming\Infrastructure\ProfileRegistry(
            (string)($this->config['paths']['encoding_params'] ?? '')
        );
        $refs = $this->profileReferences();
        $profiles = [];
        foreach ($registry->all() as $item) {
            try {
                $profile = $registry->resolve($item['name']);
            } catch (\Throwable $e) {
                continue;
            }
            $video = is_array($profile['video'] ?? null) ? $profile['video'] : [];
            $audio = is_array($profile['audio'] ?? null) ? $profile['audio'] : [];
            $hw = is_array($profile['hwaccel'] ?? null) ? $profile['hwaccel'] : [];
            $mode = (string)($hw['mode'] ?? 'off');
            $vendor = \Streaming\Kernel\EncoderCatalog::normalizeVendor((string)($hw['vendor'] ?? 'none'));
            $caps = $this->context->capabilities;
            $gpuState = 'none';
            if ($mode !== 'off') {
                foreach (\Streaming\Kernel\EncoderCatalog::vendors($caps) as $vendorRow) {
                    if ($vendorRow['value'] === $vendor) {
                        $gpuState = $vendorRow['state'] === 'verified' ? 'none' : $vendorRow['state'];
                        break;
                    }
                }
                if ($caps !== null && $caps->available && !$caps->hasEncoder((string)($video['codec'] ?? ''))) {
                    $gpuState = 'absent';
                }
            }
            $name = (string)$item['name'];
            $profiles[] = [
                'id' => $name,
                'name' => (string)($profile['display_name'] ?? $name),
                'version' => (int)$item['latest'],
                'versions' => $item['versions'],
                'video' => [
                    'codec' => (string)($video['codec'] ?? ''),
                    'preset' => (string)($video['preset'] ?? ''),
                    'bitrate' => (string)($video['bitrate'] ?? ''),
                    'resolution' => (string)($video['resolution'] ?? ''),
                    'fps' => (string)($video['fps'] ?? ''),
                    'pixFmt' => (string)($video['pixFmt'] ?? ''),
                    'rateControl' => (string)($video['rateControl'] ?? ''),
                    'maxBitrate' => (string)($video['maxBitrate'] ?? ''),
                    'bufSize' => (string)($video['bufSize'] ?? ''),
                    'crf' => (string)($video['crf'] ?? ''),
                    'cq' => (string)($video['cq'] ?? ''),
                    'profile' => (string)($video['profile'] ?? ''),
                    'level' => (string)($video['level'] ?? ''),
                    'tune' => (string)($video['tune'] ?? ''),
                    'gop' => (string)($video['gop'] ?? ''),
                    'x264Params' => (string)($video['x264Params'] ?? ''),
                ],
                'audio' => [
                    'codec' => (string)($audio['codec'] ?? ''),
                    'bitrate' => (string)($audio['bitrate'] ?? ''),
                    'samplerate' => (string)($audio['samplerate'] ?? ''),
                    'channels' => (string)($audio['channels'] ?? ''),
                    'layout' => (string)($audio['layout'] ?? ''),
                    'loudness' => (string)($audio['loudness'] ?? ''),
                ],
                'hw' => ['mode' => $mode, 'vendor' => $vendor, 'vendorLabel' => \Streaming\Kernel\EncoderCatalog::vendorLabel($vendor)],
                'gpuState' => $gpuState,
                'watermark' => is_array($profile['watermark'] ?? null) ? $profile['watermark'] : null,
                'usedBy' => $refs[$name] ?? [],
                'available' => $gpuState !== 'absent',
            ];
        }
        return [
            'profiles' => $profiles,
            'gpuCount' => count(array_filter($profiles, static fn (array $p): bool => $p['gpuState'] !== 'none')),
            'total' => count($profiles),
            'channels' => $this->profileChannels(),
            'catalog' => [
                'vendors' => \Streaming\Kernel\EncoderCatalog::vendors($this->context->capabilities),
                'videoEncoders' => \Streaming\Kernel\EncoderCatalog::videoEncoders($this->context->capabilities),
                'audioEncoders' => \Streaming\Kernel\EncoderCatalog::audioEncoders($this->context->capabilities),
                'rateControls' => \Streaming\Kernel\EncoderCatalog::rateControls(),
            ],
        ];
    }

    /**
     * 频道与其输出的编码参数引用，供「切换版本」选择。
     *
     * @return list<array<string,mixed>>
     */
    private function profileChannels(): array
    {
        $channels = [];
        foreach ($this->collectChannels() as $row) {
            $name = (string)$row['name'];
            $info = $this->configInfo($name);
            $outputs = [];
            foreach ($info['outputs'] as $output) {
                if (!is_array($output)) {
                    continue;
                }
                $outputs[] = [
                    'name' => (string)($output['name'] ?? ''),
                    'type' => (string)($output['type'] ?? ''),
                    'profile' => (string)($output['profile'] ?? ''),
                ];
            }
            $channels[] = ['name' => $name, 'outputs' => $outputs];
        }
        return $channels;
    }

    /**
     * 扫描所有 tvlist，归纳编码参数引用：<profile> => [['channel'=>..., 'output'=>..., 'version'=>...]]。
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function profileReferences(): array
    {
        $refs = [];
        foreach (\Streaming\Kernel\ChannelName::tvlistFiles($this->tvlistDir()) as $file) {
            $channel = basename($file, '.tvlist');
            $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
            $outputs = [];
            foreach ($lines as $line) {
                if (preg_match('/^#outputs\.(\d+)\.name\s+(.+)$/', $line, $m) === 1) {
                    $outputs[(int)$m[1]]['name'] = trim($m[2]);
                }
                if (preg_match('/^#outputs\.(\d+)\.profile\s+(.+)$/', $line, $m) === 1) {
                    $outputs[(int)$m[1]]['profile'] = trim($m[2]);
                }
            }
            foreach ($outputs as $output) {
                $reference = (string)($output['profile'] ?? '');
                if ($reference === '') {
                    continue;
                }
                $name = preg_replace('/@\d+$/', '', $reference) ?? $reference;
                $refs[$name][] = [
                    'channel' => $channel,
                    'output' => (string)($output['name'] ?? ''),
                    'reference' => $reference,
                ];
            }
        }
        return $refs;
    }

    /**
     * 从各频道 tvlist 的 hls/dash 输出推导发布入口（未保存 publish.json 时的兜底）。
     * 这里只给入口信息，不给状态；状态一律由 probeService() 的真实探针写入。
     *
     * @return list<array<string,mixed>>
     */
    private function derivedServiceEntries(): array
    {
        $services = [];
        foreach ($this->collectChannels() as $row) {
            $name = (string)$row['name'];
            $info = $this->configInfo($name);
            foreach ($info['outputs'] as $output) {
                if (!is_array($output)) {
                    continue;
                }
                $type = strtolower((string)($output['type'] ?? ''));
                if (!in_array($type, ['hls', 'dash'], true)) {
                    continue;
                }
                $kind = $type === 'dash' ? 'DASH' : 'HLS';
                $suffix = $type === 'dash' ? 'manifest.mpd' : 'playlist.m3u8';
                // T4-45：URL 用 channel_id，不用可读名裸拼。
                $channelId = $this->publishChannelId($name, (string)($row['channel_id'] ?? ''));
                // P1-4a：follow 输出也解析出实际目录（settings 推导），不因无显式 path 而丢失 target。
                $targetInfo = $this->publishTargetInfo($name, (string)($output['name'] ?? $type));
                $services[] = [
                    'id' => 'svc-' . $channelId . '-' . $type,
                    'channel' => $name,
                    'channel_id' => $channelId,
                    'output' => (string)($output['name'] ?? $type),
                    'kind' => $kind,
                    'mode' => 'frampp-subpath',
                    'path' => '/live/' . $channelId,
                    'port' => '',
                    'url' => '/live/' . $channelId . '/' . $suffix,
                    'access' => 'intranet',
                    'allow' => '',
                    'deny' => '',
                    'target' => (string)($targetInfo['target'] !== '' ? $targetInfo['target'] : (string)($output['path'] ?? ($output['url'] ?? ''))),
                    'segment' => (string)($targetInfo['segment'] !== '' ? $targetInfo['segment'] : (string)($output['segment'] ?? '')),
                    'checked' => 0,
                ];
            }
        }
        return $services;
    }

    /**
     * 服务访问页数据（推导模式）：没有 publish.json 时按 tvlist 生成并逐条真实探测。
     *
     * @return array<string,mixed>
     */
    private function servicesData(): array
    {
        $probe = $this->publisher();
        $services = [];
        foreach ($this->derivedServiceEntries() as $entry) {
            $entry['derived'] = true;
            $service = $this->probeService($probe, $entry);
            // W58：推导出来的只是“可发布候选”，还没写进 publish.json、也没下发站点映射；
            // 不能用探针的 404 当故障显示，否则新装机器看起来像坏了。
            $service['published'] = false;
            $service['status'] = 'unpublished';
            $services[] = $service;
        }
        return ['services' => $services] + $this->serviceStats($services) + ['source' => 'derived'];
    }

    /**
     * @return array<string,mixed>
     */
    private function planPayload(array $result): array
    {
        return [
            'channel' => $result['config']->name,
            'digest' => $result['config']->digest,
            'kind' => $result['plan']->kind,
            'processes' => array_map(static fn ($process): array => [
                'role' => $process->role,
                ApiKeys::ARGV => ApiKeys::commandOf($process),
                'labels' => $process->labels,
            ], $result['plan']->processes),
            'warnings' => $result['plan']->warnings(),
            'preflight' => $result['preflight'],
            'meta' => $result['plan']->meta,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    /**
     * 输入源：从 tvlist inputs 展开，状态与探测信息来自健康/行为数据，缺失项显式空态。
     *
     * @return list<array<string,mixed>>
     */
    private function sourcesPayload(array $info): array
    {
        $name = (string)($info['name'] ?? '');
        $pool = $name === '' ? [] : $this->store->listSources($name);
        if ($pool === []) {
            return $this->sourcesFromConfig($info);
        }
        $sources = [];
        $active = $name === '' ? null : $this->store->activeSource($name);
        $activeId = (int)($active['id'] ?? 0);
        foreach ($pool as $row) {
            $id = (int)($row['id'] ?? 0);
            $state = (string)($row['last_state'] ?? 'UNKNOWN');
            if ($id === $activeId) {
                $state = $state === 'DEAD' ? 'DEAD' : 'ACTIVE';
            }
            $sources[] = [
                'id' => 's' . $id,
                'source_id' => $id,
                'url' => (string)($row['url'] ?? ''),
                'role' => $id === $activeId ? '当前源' : '备源',
                'proto' => (string)($row['last_protocol'] ?? 'auto'),
                'priority' => (int)($row['priority'] ?? 0),
                'ordinal' => (int)($row['ordinal'] ?? 0),
                'state' => $state,
                'probe' => (int)($row['last_probe_at'] ?? 0) > 0
                    ? (($row['last_state'] ?? '') === 'HEALTHY' ? '通过' : '失败')
                    : '—',
                'probe_ms' => isset($row['probe_ms']) ? (int)$row['probe_ms'] : null,
                'failures' => (int)($row['fail_count'] ?? 0),
                'suppress_until' => isset($row['suppress_until']) ? (int)$row['suppress_until'] : null,
                'next_retry_at' => isset($row['next_retry_at']) ? (int)$row['next_retry_at'] : null,
                'reason' => (string)($row['last_reason'] ?? ''),
                'disabled' => (int)($row['disabled'] ?? 0) === 1,
            ];
        }
        return $sources;
    }

    /**
     * 源池尚未同步（频道从未 reconcile）时的兜底：按配置顺序展示。
     *
     * @param array<string,mixed> $info
     * @return list<array<string,mixed>>
     */
    private function sourcesFromConfig(array $info): array
    {
        $sources = [];
        $inputs = is_array($info['inputs'] ?? null) ? $info['inputs'] : [];
        foreach ($inputs as $index => $input) {
            if (!is_array($input)) {
                continue;
            }
            $sources[] = [
                'id' => 's' . ($index + 1),
                'source_id' => $index + 1,
                'url' => (string)($input['url'] ?? ''),
                'role' => $index === 0 ? '主源' : '备源',
                'proto' => (string)($input['protocol'] ?? $input['format'] ?? 'auto'),
                'priority' => (int)($input['priority'] ?? (100 - $index * 10)),
                'ordinal' => (int)($input['ordinal'] ?? $index),
                'state' => $index === 0 ? 'UNKNOWN' : 'UNKNOWN',
                'probe' => '—',
                'probe_ms' => null,
                'failures' => 0,
                'suppress_until' => null,
                'next_retry_at' => null,
                'reason' => '',
                'disabled' => false,
            ];
        }
        return $sources;
    }

    /**
     * 输出：从 tvlist outputs 归纳。
     *
     * @return list<array<string,mixed>>
     */
    private function outputsPayload(string $name, array $info): array
    {
        $outputs = [];
        $items = is_array($info['outputs'] ?? null) ? $info['outputs'] : [];
        foreach ($items as $output) {
            if (!is_array($output)) {
                continue;
            }
            $outputs[] = [
                'name' => (string)($output['name'] ?? ''),
                'type' => (string)($output['type'] ?? ''),
                'profile' => (string)($output['profile'] ?? ''),
                'target' => (string)($output['path'] ?? ($output['url'] ?? '')),
                'role' => (string)($output['role'] ?? '—'),
            ];
        }
        return $outputs;
    }

    /**
     * 日志：读取 var/log 下实例日志尾部（不存在则空态）。仅读取，不写。
     *
     * @return list<array<string,mixed>>
     */
    /**
     * 下载故障快照对应的完整日志（只允许日志目录内的文件）。
     *
     * @param array<string,mixed> $incident
     */
    private function downloadIncidentLog(array $incident): void
    {
        $path = (string)($incident['log_path'] ?? '');
        $root = rtrim((string)($this->config['paths']['logs'] ?? ''), '/\\');
        $real = $path !== '' ? realpath($path) : false;
        $rootReal = $root !== '' ? realpath($root) : false;
        $inside = $real !== false && $rootReal !== false
            && ($real === $rootReal || str_starts_with($real . DIRECTORY_SEPARATOR, $rootReal . DIRECTORY_SEPARATOR));
        if (!$inside || !is_file($real)) {
            throw new HttpError(404, '日志文件不可用');
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="incident-' . (int)($incident['id'] ?? 0) . '.log"');
        header('Cache-Control: no-store');
        // 逐行读取 + 掩码，避免把整份大日志读进内存，也避免凭据随下载外泄。
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            throw new HttpError(404, '日志文件不可用');
        }
        while (($line = fgets($handle)) !== false) {
            echo \Streaming\Kernel\IncidentRecorder::sanitize(rtrim($line, "\r\n")) . "\n";
        }
        fclose($handle);
    }

    /**
     * T4-77：运行列表行。不返回 argv 原文与日志绝对路径；只给元数据与可用性。
     *
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    private function runSummaryFor(array $run): array
    {
        $argv = $this->decodeRunArgv($run);
        $real = $this->runLogRealPath($run);
        $state = (string)($run['state'] ?? '');
        $exitReason = (string)($run['exit_reason'] ?? '');
        if ($exitReason === '') {
            $exitReason = \Streaming\Kernel\RunOutput::exitReason(
                isset($run['exit_code']) ? (int)$run['exit_code'] : null,
                isset($run['exit_signal']) ? (int)$run['exit_signal'] : null,
                $state
            );
        }
        return [
            'id' => (string)($run['id'] ?? ''),
            'task_id' => (string)($run['task_id'] ?? ''),
            'attempt' => (int)($run['attempt'] ?? 0),
            'state' => $state,
            'pid' => isset($run['pid']) ? (int)$run['pid'] : null,
            'pgid' => isset($run['pgid']) ? (int)$run['pgid'] : null,
            'started_at' => (int)($run['started_at'] ?? 0),
            'ended_at' => isset($run['ended_at']) ? (int)$run['ended_at'] : null,
            'exit_code' => isset($run['exit_code']) ? (int)$run['exit_code'] : null,
            'exit_signal' => isset($run['exit_signal']) ? (int)$run['exit_signal'] : null,
            'exit_reason' => $exitReason,
            'log_level' => isset($run['log_level']) && $run['log_level'] !== '' ? (string)$run['log_level'] : null,
            'log_full' => isset($run['log_full']) && $run['log_full'] !== null ? (bool)$run['log_full'] : null,
            'has_argv' => $argv !== null,
            'argv_recorded' => $argv !== null,
            'log_available' => $real !== null,
            'log_bytes' => $real !== null ? (int)(@filesize($real) ?: 0) : 0,
            'log_running' => $state === 'RUNNING',
            'log_updated_at' => $real !== null ? (int)(@filemtime($real) ?: 0) : null,
        ];
    }

    /**
     * T4-78：实例日志文件名 → run_id 映射（仅 HTML 页面数据用，供「日志」tab 的「完整输出」入口定位同一运行）。
     *
     * @return array<string,string>
     */
    private function runLogMap(string $name): array
    {
        $map = [];
        foreach ($this->store->listRuns($name, 100) as $run) {
            $path = trim((string)($run['log_path'] ?? ''));
            if ($path !== '') {
                $map[basename($path)] = (string)($run['id'] ?? '');
            }
        }
        return $map;
    }

    /**
     * T4-78：「运行输出」页数据——运行摘要列表、选中运行详情（含脱敏命令/日志位置/级别/完整标记）、
     * 当前频道与全局输出记录设置。仅 HTML 页面使用；API 仍走 runs/{id} 等既有诊断接口。
     *
     * @return array<string,mixed>
     */
    private function runOutputPageData(string $name, string $requestedRunId): array
    {
        $rawRuns = $this->store->listRuns($name, 50);
        $runs = array_map(
            fn (array $run): array => $this->runSummaryFor($run),
            $rawRuns
        );
        $selectedId = '';
        $detail = null;
        $candidates = [];
        if ($requestedRunId !== '') {
            $candidates[] = $requestedRunId;
        }
        if ($rawRuns !== []) {
            $candidates[] = (string)($rawRuns[0]['id'] ?? '');
        }
        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            $run = $this->store->getRunForChannel($name, $candidate);
            if ($run !== null) {
                $selectedId = $candidate;
                $detail = $this->runDetailFor($run);
                break;
            }
        }

        $channelLevel = 'inherit';
        $channelFull = 'inherit';
        $raw = (string)($this->configInfo($name)['raw'] ?? '');
        if ($raw !== '') {
            try {
                $cfg = (new \Streaming\Kernel\ConfigLoader())->loadString($raw, $name);
                $lv = $cfg->get('log.ffmpegLevel', 'inherit');
                if (is_string($lv) && $lv !== '') {
                    $channelLevel = $lv;
                }
                $fl = $cfg->get('log.fullOutput', 'inherit');
                if (is_string($fl) && $fl !== '') {
                    $channelFull = $fl;
                }
            } catch (\Throwable $e) {
                // 配置解析失败时按继承全局展示；错误由页面其它位置说明。
            }
        }
        $globalLevel = (string)($this->config['runtime']['log_ffmpeg_level'] ?? \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL);
        if (!in_array($globalLevel, \Streaming\Contract\RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
            $globalLevel = \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL;
        }
        $globalFull = $this->config['runtime']['log_ffmpeg_full'] ?? \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        if (!is_bool($globalFull)) {
            $globalFull = \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        }

        return [
            'runs' => $runs,
            'selected_run_id' => $selectedId,
            'run' => $detail,
            'settings' => [
                'channel_level' => $channelLevel,
                'channel_full' => $channelFull,
                'global_level' => $globalLevel,
                'global_full' => $globalFull,
            ],
            'retention' => $this->logRetentionInfo($name),
        ];
    }

    /**
     * T4-77：单次运行详情（诊断接口）。包含脱敏 argv/命令、退出原因、日志与 .cmd 位置、级别与是否完整。
     *
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    private function runDetailFor(array $run): array
    {
        $argv = $this->decodeRunArgv($run);
        $real = $this->runLogRealPath($run);
        $declaredLog = $this->runLogDeclaredPath($run);
        $cmdPath = null;
        $cmdAvailable = false;
        if ($declaredLog !== null) {
            $candidate = $declaredLog . '.cmd';
            $inside = $this->runLogDeclaredPath(['log_path' => $candidate]);
            if ($inside !== null && is_file($candidate)) {
                $cmdPath = $candidate;
                $cmdAvailable = true;
            }
        }
        $detail = $this->runSummaryFor($run);
        $detail['role'] = isset($run['role']) ? (string)$run['role'] : null;
        $detail['channel'] = isset($run['channel']) ? (string)$run['channel'] : null;
        $detail['argv'] = $argv !== null ? \Streaming\Kernel\RunOutput::sanitizeArgv($argv) : null;
        $detail['command'] = $argv !== null ? \Streaming\Kernel\RunOutput::commandLine($argv) : null;
        // 日志文件位置仅在本诊断接口返回（绝对路径来自 task_runs.log_path，且必须在日志根内）。
        $detail['log_path'] = $declaredLog;
        $detail['cmd_path'] = $cmdPath;
        $detail['cmd_available'] = $cmdAvailable;
        $detail['log_available'] = $real !== null;
        $detail['log_bytes'] = $real !== null ? (int)(@filesize($real) ?: 0) : 0;
        $detail['log_lines'] = $real !== null ? \Streaming\Kernel\RunOutput::countLines($real) : null;
        $detail['log_updated_at'] = $real !== null ? (int)(@filemtime($real) ?: 0) : null;
        return $detail;
    }

    /**
     * @param array<string,mixed> $run
     * @return list<string>|null
     */
    private function decodeRunArgv(array $run): ?array
    {
        $raw = $run['argv'] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }
        return array_map(static fn (mixed $arg): string => is_scalar($arg) ? (string)$arg : (string)json_encode($arg), $decoded);
    }

    private function logsRootReal(): ?string
    {
        $root = rtrim((string)($this->config['paths']['logs'] ?? ''), '/\\');
        if ($root === '') {
            return null;
        }
        $real = realpath($root);
        return $real !== false ? $real : null;
    }

    /**
     * 日志文件的真实路径：必须存在且位于配置的日志根目录内（防止越权读取）。
     *
     * @param array<string,mixed> $run
     */
    private function runLogRealPath(array $run): ?string
    {
        $path = trim((string)($run['log_path'] ?? ''));
        if ($path === '') {
            return null;
        }
        $root = $this->logsRootReal();
        if ($root === null) {
            return null;
        }
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            return null;
        }
        return ($real === $root || str_starts_with($real . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) ? $real : null;
    }

    /**
     * 日志文件声明位置（文件被清理后仍返回服务器位置；同样限制在日志根内）。
     *
     * @param array<string,mixed> $run
     */
    private function runLogDeclaredPath(array $run): ?string
    {
        $path = trim((string)($run['log_path'] ?? ''));
        if ($path === '') {
            return null;
        }
        $root = $this->logsRootReal();
        if ($root === null) {
            return null;
        }
        $real = realpath($path);
        if ($real !== false) {
            return ($real === $root || str_starts_with($real . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) ? $real : null;
        }
        $parent = realpath(dirname($path));
        if ($parent === false) {
            return null;
        }
        return ($parent === $root || str_starts_with($parent . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) ? $path : null;
    }

    /**
     * 日志保留信息（供 runs 列表提示容量过小）。
     *
     * @return array<string,mixed>
     */
    private function logRetentionInfo(string $channel): array
    {
        $keepDays = max(1, (int)($this->config['runtime']['log_keep_days'] ?? 7));
        $maxBytes = max(0, (int)($this->config['runtime']['log_max_bytes_per_channel'] ?? 524288000));
        $dir = rtrim((string)($this->config['paths']['logs'] ?? ''), '/\\') . '/instances/' . $channel;
        $used = 0;
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                $used += (int)(@filesize($file) ?: 0);
            }
        }
        $over = $maxBytes > 0 && $used > $maxBytes;
        return [
            'keep_days' => $keepDays,
            'max_bytes_per_channel' => $maxBytes,
            'used_bytes' => $used,
            'over_quota' => $over,
            'hint' => $over
                ? '每频道日志占用超过上限；运行中与最近完成/异常运行的日志优先保留，请调大每频道日志上限或缩短保留天数'
                : '',
        ];
    }

    /**
     * T4-77：完整输出分块只读（按字节 offset/limit），download=1 下载脱敏全文。
     */
    private function handleRunLog(string $name, string $runId): void
    {
        $run = $this->store->getRunForChannel($name, $runId);
        if ($run === null) {
            throw new HttpError(404, '运行记录不存在');
        }
        if ((string)($_GET['download'] ?? '') === '1') {
            $this->downloadRunLog($run);
            return;
        }
        $offsetRaw = $_GET['offset'] ?? '0';
        $limitRaw = $_GET['limit'] ?? '65536';
        if (!is_string($offsetRaw) || preg_match('/^\d+$/', $offsetRaw) !== 1) {
            throw new HttpError(400, 'offset 必须是非负整数');
        }
        if (!is_string($limitRaw) || preg_match('/^\d+$/', $limitRaw) !== 1) {
            throw new HttpError(400, 'limit 必须是正整数');
        }
        $offset = (int)$offsetRaw;
        $limit = (int)$limitRaw;
        if ($limit < 1 || $limit > 1048576) {
            throw new HttpError(400, 'limit 范围 1-1048576');
        }
        $summary = $this->runSummaryFor($run);
        $real = $this->runLogRealPath($run);
        if ($real === null) {
            $this->json(['ok' => true, 'data' => [
                'channel' => $name,
                'run_id' => $runId,
                'available' => false,
                'content' => '',
                'offset' => $offset,
                'limit' => $limit,
                'next_offset' => $offset,
                'total_bytes' => 0,
                'total_lines' => 0,
                'eof' => true,
                'log_running' => $summary['log_running'],
                'log_level' => $summary['log_level'],
                'log_full' => $summary['log_full'],
                'message' => '日志文件不可用（已按保留策略清理或未生成）',
            ]]);
            return;
        }
        $total = (int)(@filesize($real) ?: 0);
        $handle = @fopen($real, 'rb');
        $raw = '';
        if ($handle !== false) {
            if ($offset < $total) {
                @fseek($handle, $offset);
                $raw = (string)fread($handle, min($limit, $total - $offset));
                // 块尾尽量落在行尾（最多再读 4KB）：避免令牌/凭据被切在两块之间导致掩码失效。
                $raw = $this->extendChunkToLineEnd($handle, $raw, $total, $offset + strlen($raw));
                // 不把多字节 UTF-8 字符切在半截：块尾不完整时补读最多 3 字节（块可能略大于 limit）。
                $raw = $this->completeUtf8Chunk($handle, $raw, $total, $offset + strlen($raw));
            }
            fclose($handle);
        }
        $next = $offset + strlen($raw);
        $this->json(['ok' => true, 'data' => [
            'channel' => $name,
            'run_id' => $runId,
            'available' => true,
            'content' => \Streaming\Kernel\IncidentRecorder::sanitize($raw),
            'offset' => $offset,
            'limit' => $limit,
            'next_offset' => $next,
            'total_bytes' => $total,
            'total_lines' => \Streaming\Kernel\RunOutput::countLines($real) ?? 0,
            'eof' => $next >= $total,
            'log_running' => $summary['log_running'],
            'log_level' => $summary['log_level'],
            'log_full' => $summary['log_full'],
            'message' => '',
        ]]);
    }

    /**
     * T4-77：分块读取时把块尾补到行尾（最多再读 4KB），避免凭据跨块被切开导致掩码失效。
     *
     * @param resource $handle
     */
    private function extendChunkToLineEnd($handle, string $raw, int $total, int $readEnd): string
    {
        if ($raw === '' || str_ends_with($raw, "\n") || $readEnd >= $total) {
            return $raw;
        }
        $more = (string)fread($handle, min(4096, $total - $readEnd));
        if ($more === '') {
            return $raw;
        }
        $pos = strpos($more, "\n");
        return $raw . ($pos === false ? $more : substr($more, 0, $pos + 1));
    }

    /**
     * T4-77：分块读取时补齐块尾被切断的 UTF-8 多字节字符（最多补 3 字节）。
     *
     * @param resource $handle
     */
    private function completeUtf8Chunk($handle, string $raw, int $total, int $readEnd): string
    {
        $len = strlen($raw);
        if ($len === 0) {
            return $raw;
        }
        for ($back = 1; $back <= 3 && $back <= $len; $back++) {
            $byte = ord($raw[$len - $back]);
            if ($byte < 0x80) {
                return $raw;
            }
            if (($byte & 0xC0) === 0xC0) {
                $expected = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);
                $missing = $expected - $back;
                if ($missing > 0 && $readEnd < $total) {
                    $extra = (string)fread($handle, min($missing, $total - $readEnd));
                    return $raw . $extra;
                }
                return $raw;
            }
        }
        return $raw;
    }

    /**
     * T4-77：下载脱敏后的完整输出（逐行读取，不把整份大日志载入内存）。
     *
     * @param array<string,mixed> $run
     */
    private function downloadRunLog(array $run): void
    {
        $real = $this->runLogRealPath($run);
        if ($real === null) {
            throw new HttpError(404, '日志文件不可用');
        }
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            throw new HttpError(404, '日志文件不可用');
        }
        $safeName = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($run['id'] ?? 'run')) ?: 'run';
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="run-' . $safeName . '.log"');
        header('Cache-Control: no-store');
        while (($line = fgets($handle)) !== false) {
            echo \Streaming\Kernel\IncidentRecorder::sanitize($line);
        }
        fclose($handle);
    }

    /**
     * T4-77：最近一次异常退出摘要；正常计划内停止返回 summary=null。
     *
     * @return array<string,mixed>
     */
    private function buildExitSummary(string $channel): array
    {
        $events = $this->store->listEvents($channel, 100);
        $latest = $this->store->latestFinishedRunForChannel($channel);
        $abnormal = $this->store->latestAbnormalRunForChannel($channel);
        $summary = null;
        if ($latest !== null && strtoupper((string)($latest['state'] ?? '')) === 'STOPPED') {
            $latestEnd = (int)($latest['ended_at'] ?? $latest['started_at'] ?? 0);
            $abnormalEnd = $abnormal !== null ? (int)($abnormal['ended_at'] ?? $abnormal['started_at'] ?? 0) : 0;
            if ($abnormal !== null && $abnormalEnd > $latestEnd) {
                // 正常停止之后又发生异常退出：以更近的异常为准。
                $summary = $this->exitSummaryFromRun($channel, $abnormal, $events);
            } else {
                // 正常计划内停止：没有新的异常则返回空；健康检查失败/启动失败等无退出码的事件仍给出原因。
                $event = $this->latestAbnormalEvent($events, (string)($latest['task_id'] ?? ''), $latestEnd);
                if ($event !== null) {
                    $summary = $this->exitSummaryFromEvent($channel, $event, $latest, $events);
                }
            }
        } elseif ($abnormal !== null) {
            // 最近一次异常退出（即使之后已自动重启并正常运行）仍是最近异常摘要。
            $summary = $this->exitSummaryFromRun($channel, $abnormal, $events);
        } else {
            $event = $this->latestAbnormalEvent($events, null, 0);
            if ($event !== null) {
                $summary = $this->exitSummaryFromEvent($channel, $event, $latest, $events);
            }
        }
        return ['channel' => $channel, 'abnormal' => $summary !== null, 'summary' => $summary];
    }

    /**
     * @param array<string,mixed> $run
     * @param list<array<string,mixed>> $events
     * @return array<string,mixed>
     */
    private function exitSummaryFromRun(string $channel, array $run, array $events): array
    {
        $reason = (string)($run['exit_reason'] ?? '');
        if ($reason === '' || $reason === 'unknown') {
            $reason = \Streaming\Kernel\RunOutput::exitReason(
                isset($run['exit_code']) ? (int)$run['exit_code'] : null,
                isset($run['exit_signal']) ? (int)$run['exit_signal'] : null,
                (string)($run['state'] ?? '')
            );
        }
        $exitCode = isset($run['exit_code']) ? (int)$run['exit_code'] : null;
        $exitSignal = isset($run['exit_signal']) ? (int)$run['exit_signal'] : null;
        $taskId = (string)($run['task_id'] ?? '');
        $argv = $this->decodeRunArgv($run);
        $summary = [
            'run_id' => (string)($run['id'] ?? ''),
            'task_id' => $taskId,
            'role' => isset($run['role']) ? (string)$run['role'] : null,
            'started_at' => isset($run['started_at']) ? (int)$run['started_at'] : null,
            'ended_at' => isset($run['ended_at']) ? (int)$run['ended_at'] : null,
            'exit_code' => $exitCode,
            'exit_signal' => $exitSignal,
            'exit_reason' => $reason,
            'reason_text' => \Streaming\Kernel\RunOutput::exitReasonText($reason, $exitCode, $exitSignal),
            'reason_detail' => '',
            'task_state' => isset($run['task_state']) ? (string)$run['task_state'] : null,
            'attempts' => isset($run['task_attempts']) ? (int)$run['task_attempts'] : 0,
            'next_attempt_at' => isset($run['task_next_attempt_at']) ? (int)$run['task_next_attempt_at'] : null,
            'quarantined' => (string)($run['task_state'] ?? '') === 'QUARANTINED',
            'argv_recorded' => $argv !== null,
            'log_available' => $this->runLogRealPath($run) !== null,
            'log_level' => isset($run['log_level']) && $run['log_level'] !== '' ? (string)$run['log_level'] : null,
            'log_full' => isset($run['log_full']) && $run['log_full'] !== null ? (bool)$run['log_full'] : null,
            'events' => $this->relatedRunEvents($events, $taskId, (int)($run['started_at'] ?? 0)),
            'incident' => $this->incidentForRun($channel, (string)($run['id'] ?? '')),
        ];
        return $summary;
    }

    /**
     * @param array<string,mixed> $event
     * @param array<string,mixed>|null $run
     * @param list<array<string,mixed>> $events
     * @return array<string,mixed>
     */
    private function exitSummaryFromEvent(string $channel, array $event, ?array $run, array $events): array
    {
        $taskId = (string)($event['task_id'] ?? ($run['task_id'] ?? ''));
        $task = $taskId !== '' ? $this->store->getTask($taskId) : null;
        $reason = $this->abnormalEventReason($event) ?? 'unknown';
        $endedAt = (int)($event['at'] ?? 0);
        $detail = \Streaming\Kernel\IncidentRecorder::sanitize((string)($event['reason'] ?? ''));
        $taskState = $task !== null ? (string)($task['state'] ?? '') : (string)($run['task_state'] ?? '');
        return [
            'run_id' => isset($run['id']) ? (string)$run['id'] : null,
            'task_id' => $taskId !== '' ? $taskId : null,
            'role' => isset($run['role']) ? (string)$run['role'] : ($task !== null ? (string)($task['role'] ?? '') : null),
            'started_at' => isset($run['started_at']) ? (int)$run['started_at'] : null,
            'ended_at' => $endedAt,
            'exit_code' => null,
            'exit_signal' => null,
            'exit_reason' => $reason,
            'reason_text' => \Streaming\Kernel\RunOutput::exitReasonText($reason, null, null),
            'reason_detail' => $detail,
            'task_state' => $taskState !== '' ? $taskState : null,
            'attempts' => $task !== null ? (int)($task['attempts'] ?? 0) : 0,
            'next_attempt_at' => $task !== null && isset($task['next_attempt_at']) ? (int)$task['next_attempt_at'] : null,
            'quarantined' => $taskState === 'QUARANTINED',
            'argv_recorded' => false,
            'log_available' => false,
            'log_level' => null,
            'log_full' => null,
            'events' => $this->relatedRunEvents($events, $taskId, isset($run['started_at']) ? (int)$run['started_at'] : $endedAt),
            'incident' => $this->incidentForRun($channel, isset($run['id']) ? (string)$run['id'] : ''),
        ];
    }

    /**
     * @param list<array<string,mixed>> $events
     * @return array<string,mixed>|null
     */
    private function latestAbnormalEvent(array $events, ?string $taskId, int $minAt): ?array
    {
        foreach ($events as $event) {
            if ($taskId !== null && $taskId !== '' && (string)($event['task_id'] ?? '') !== $taskId) {
                continue;
            }
            if ((int)($event['at'] ?? 0) < $minAt) {
                continue;
            }
            if ($this->abnormalEventReason($event) !== null) {
                return $event;
            }
        }
        return null;
    }

    /**
     * 无运行级退出码可依时，从事件归因异常原因（健康检查失败 / 启动失败 / 隔离）。
     *
     * @param array<string,mixed> $event
     */
    private function abnormalEventReason(array $event): ?string
    {
        $kind = (string)($event['kind'] ?? '');
        $reason = strtolower(trim((string)($event['reason'] ?? '')));
        if ($kind === 'task.spawn_failed' || $kind === 'task.start_blocked') {
            return 'spawn';
        }
        if ($kind === 'task.restart' && $reason === 'health') {
            return 'health';
        }
        if (in_array($kind, ['task.backoff', 'task.quarantined'], true) && in_array($reason, ['health', 'spawn'], true)) {
            return $reason;
        }
        return null;
    }

    /**
     * @param list<array<string,mixed>> $events
     * @return list<array<string,mixed>>
     */
    private function relatedRunEvents(array $events, string $taskId, int $sinceAt): array
    {
        $out = [];
        foreach ($events as $event) {
            if ($taskId !== '' && (string)($event['task_id'] ?? '') !== $taskId) {
                continue;
            }
            if ((int)($event['at'] ?? 0) < $sinceAt - 1) {
                continue;
            }
            $out[] = [
                'id' => (int)($event['id'] ?? 0),
                'kind' => (string)($event['kind'] ?? ''),
                'reason' => \Streaming\Kernel\IncidentRecorder::sanitize((string)($event['reason'] ?? '')),
                'detail' => \Streaming\Kernel\IncidentRecorder::sanitize((string)($event['detail'] ?? '')),
                'at' => (int)($event['at'] ?? 0),
            ];
            if (count($out) >= 5) {
                break;
            }
        }
        return $out;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function incidentForRun(string $channel, string $runId): ?array
    {
        if ($runId === '') {
            return null;
        }
        foreach ($this->store->listIncidents($channel, 20) as $incident) {
            if ((string)($incident['run_id'] ?? '') !== $runId) {
                continue;
            }
            return [
                'id' => (int)($incident['id'] ?? 0),
                'reason' => (string)($incident['reason'] ?? ''),
                'created_at' => (int)($incident['created_at'] ?? 0),
                'exit_code' => isset($incident['exit_code']) ? (int)$incident['exit_code'] : null,
                'exit_signal' => isset($incident['exit_signal']) ? (int)$incident['exit_signal'] : null,
                'log_bytes' => (int)($incident['log_bytes'] ?? 0),
                'snapshot_bytes' => (int)($incident['snapshot_bytes'] ?? 0),
                'head' => (string)($incident['head'] ?? ''),
                'tail' => (string)($incident['tail'] ?? ''),
            ];
        }
        return null;
    }

    private function logsPayload(string $name): array
    {
        $logDir = rtrim((string)($this->config['paths']['logs'] ?? ''), '/\\') . '/instances/' . $name;
        $entries = [];
        foreach (glob($logDir . '/*.log*') ?: [] as $file) {
            // T4-77：`.cmd` 命令文本不是实例日志，不列进日志尾部。
            if (str_ends_with($file, '.cmd')) {
                continue;
            }
            $lines = \Streaming\Kernel\IncidentRecorder::readTailLines($file, 120);
            $entries[] = [
                'file' => basename($file),
                'lines' => array_map(
                    static fn (string $line): string => \Streaming\Kernel\IncidentRecorder::sanitize($line),
                    $lines
                ),
                'updated_at' => (int)@filemtime($file),
            ];
        }
        usort($entries, static fn (array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);
        return $entries;
    }

    /**
     * 频道配置数据（tvlist 原文）；解析失败返回空数组（只读展示不抛异常）。
     *
     * @param array<string,mixed>|null $info
     * @return array<string,mixed>
     */
    private function channelConfigData(string $name, ?array $info = null): array
    {
        $info ??= $this->configInfo($name);
        $raw = (string)($info['raw'] ?? '');
        if ($raw === '') {
            return [];
        }
        try {
            return (new \Streaming\Kernel\ConfigLoader())->loadString($raw, $name)->data ?? [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 2026-12-31（1.0.4）：解析频道预览 HLS 输出目录与入口。
     * 优先主任务行的 output_target（含默认/内存盘/服务访问解析后的真实目录），
     * 其次配置内第一个 HLS 输出 path；entry 优先 playlist.m3u8，旧目录回落 master.m3u8。
     *
     * @param array<string,mixed>|null $info
     * @return array{dir:string,entry:string}
     */
    private function previewStreamFor(string $name, ?array $info = null): array
    {
        $info ??= $this->configInfo($name);
        $configData = $this->channelConfigData($name, $info);
        $tasks = $this->store->listTasks($name);
        $main = null;
        foreach ($tasks as $task) {
            if ((string)($task['role'] ?? '') === 'main') {
                $main = $task;
                break;
            }
        }
        if ($main === null && $tasks !== []) {
            $main = $tasks[0];
        }
        $dir = '';
        if ($main !== null) {
            $resolved = \Streaming\Kernel\StreamSummary::outputDir($configData, $main);
            if (strtolower((string)($resolved['kind'] ?? '')) === 'hls') {
                $dir = rtrim((string)($resolved['dir'] ?? ''), '/\\');
            }
        }
        if ($dir === '') {
            foreach ((array)($configData['outputs'] ?? []) as $output) {
                if (is_array($output) && strtolower((string)($output['type'] ?? '')) === 'hls') {
                    $path = trim((string)($output['path'] ?? ''));
                    if ($path !== '') {
                        $dir = rtrim($path, '/\\');
                        break;
                    }
                }
            }
        }
        $entry = '';
        if ($dir !== '') {
            if (is_file($dir . '/playlist.m3u8')) {
                $entry = 'playlist.m3u8';
            } elseif (is_file($dir . '/master.m3u8')) {
                $entry = 'master.m3u8';
            }
        }
        return ['dir' => $dir, 'entry' => $entry];
    }

    /**
     * 预览图目录解析：优先显式 preview.path；否则内存盘输出 <media>/preview/<channel_id>；
     * 否则 HLS 输出目录下 preview/；兼容旧 <media>/<name>/preview 只读回落。
     *
     * @param array<string,mixed>|null $info
     */
    private function previewImageDirFor(string $name, ?array $info = null): string
    {
        $info ??= $this->configInfo($name);
        $configData = $this->channelConfigData($name, $info);
        $explicit = trim((string)($configData['preview']['path'] ?? ''));
        if ($explicit !== '' && preg_match('#^(/|[A-Za-z]:[\\\\/])#', $explicit) === 1
            && preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $explicit) !== 1) {
            return rtrim($explicit, '/\\');
        }
        $mediaRoot = rtrim((string)($this->config['paths']['media'] ?? ''), '/\\');
        $channelId = $this->channelIdForName($name);
        $hasMemory = strtolower((string)($configData['storage']['type'] ?? 'disk')) === 'tmpfs';
        foreach ((array)($configData['outputs'] ?? []) as $output) {
            if (is_array($output) && strtolower((string)($output['storage']['mode'] ?? '')) === 'memory') {
                $hasMemory = true;
                break;
            }
        }
        $candidates = [];
        if ($hasMemory && $mediaRoot !== '' && $channelId !== '') {
            $candidates[] = $mediaRoot . '/preview/' . $channelId;
        }
        $stream = $this->previewStreamFor($name, $info);
        if ($stream['dir'] !== '') {
            $candidates[] = rtrim($stream['dir'], '/\\') . '/preview';
        }
        if ($mediaRoot !== '' && $name !== '') {
            $candidates[] = $mediaRoot . '/' . $name . '/preview';
        }
        foreach (array_values(array_unique($candidates)) as $candidate) {
            if (is_dir($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    /**
     * 预览图列表：按实际预览目录读取图片；URL 走管理面只读图片代理。
     *
     * @return list<array<string,mixed>>
     */
    private function previewsPayload(string $name): array
    {
        $dir = $this->previewImageDirFor($name);
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $root = realpath($dir);
        $previews = [];
        foreach (glob($dir . '/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}', GLOB_BRACE) ?: [] as $file) {
            $real = realpath($file);
            if ($root === false || $real === false || !is_file($real)
                || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $base = basename($file);
            $previews[] = [
                'name' => $base,
                'path' => $file,
                'url' => '/admin/api/v1/channels/' . rawurlencode($name) . '/preview-image/' . rawurlencode($base),
                'size' => (int)@filesize($real),
                'at' => (int)@filemtime($real),
            ];
        }
        usort($previews, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        return array_slice($previews, 0, 60);
    }

    /**
     * 播放摘要：从 HLS 输出目录读取 playlist.m3u8（旧目录回落 master.m3u8）的真实信息。
     *
     * @return array<string,mixed>
     */
    private function playlistPayload(string $name): array
    {
        $info = $this->configInfo($name);
        $stream = $this->previewStreamFor($name, $info);
        $dir = $stream['dir'];
        if ($dir === '' || !is_dir($dir)) {
            return ['available' => false, 'path' => $dir, 'reason' => '该频道没有 HLS 输出'];
        }
        $entry = $stream['entry'];
        if ($entry === '') {
            return ['available' => false, 'path' => $dir, 'reason' => 'playlist 尚未生成'];
        }
        $playlistPath = rtrim($dir, '/\\') . '/' . $entry;
        $lines = file($playlistPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $mediaSequence = null;
        $endList = false;
        $variants = 0;
        foreach ($lines as $line) {
            if (preg_match('/#EXT-X-MEDIA-SEQUENCE:(\d+)/', $line, $m) === 1) {
                $mediaSequence = (int)$m[1];
            }
            if (str_contains($line, '#EXT-X-ENDLIST')) {
                $endList = true;
            }
            if (str_starts_with($line, '#EXT-X-STREAM-INF')) {
                $variants++;
            }
        }
        return [
            'available' => true,
            'path' => $dir,
            'entry' => $entry,
            'master' => $playlistPath,
            'media_sequence' => $mediaSequence,
            'endlist' => $endList,
            'variants' => $variants,
            'updated_at' => (int)@filemtime($playlistPath),
        ];
    }

    /**
     * 预览相对路径校验：允许 1–4 层安全子目录（ABR 的 rendition_x.m3u8 / rendition_x/seg.ts），
     * 拒绝空段、.、..、反斜杠、控制字符与非常规字符。
     */
    private function normalizePreviewRel(string $rel): ?string
    {
        if ($rel === '' || strlen($rel) > 255 || str_contains($rel, "\0") || str_contains($rel, '\\')) {
            return null;
        }
        $parts = explode('/', $rel);
        if (count($parts) > 4) {
            return null;
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
            if (preg_match('/^[A-Za-z0-9._-]+$/', $part) !== 1) {
                return null;
            }
        }
        return implode('/', $parts);
    }

    /**
     * 2026-12-31（1.0.4）：管理面只读预览流代理。
     * 从频道 HLS 输出目录读取 playlist/master/变体/切片/init；仅管理员会话；只读、no-store。
     */
    private function handlePreviewFile(string $name, string $rel, string $principal): void
    {
        if ($principal !== 'session') {
            $this->json(['ok' => false, 'code' => 'forbidden', 'message' => '预览仅对已登录管理员开放'], 403);
            return;
        }
        $info = $this->configInfo($name);
        if (!$info['exists'] && $this->store->getChannel($name) === null) {
            throw new HttpError(404, "频道不存在: {$name}");
        }
        $safeRel = $this->normalizePreviewRel($rel);
        if ($safeRel === null) {
            throw new HttpError(403, '预览路径不合法');
        }
        $ext = strtolower(pathinfo($safeRel, PATHINFO_EXTENSION));
        $mimes = [
            'm3u8' => 'application/vnd.apple.mpegurl',
            'ts' => 'video/mp2t',
            'm4s' => 'video/iso.segment',
            'mp4' => 'video/mp4',
            'aac' => 'audio/aac',
        ];
        if (!isset($mimes[$ext])) {
            throw new HttpError(403, '不支持预览该文件类型');
        }
        $stream = $this->previewStreamFor($name, $info);
        $dir = $stream['dir'];
        if ($dir === '' || !is_dir($dir)) {
            throw new HttpError(404, '暂无可播放的输出');
        }
        $root = realpath($dir);
        $file = realpath($dir . '/' . $safeRel);
        if ($root === false || $file === false || !is_file($file)) {
            throw new HttpError(404, '预览文件不存在');
        }
        if ($file !== $root && !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            throw new HttpError(403, '预览路径越界');
        }
        $this->streamPreviewFile($file, $mimes[$ext]);
    }

    /**
     * 2026-12-31（1.0.4）：管理面只读预览图代理（仅管理员会话；jpg/jpeg/png；单 basename）。
     */
    private function handlePreviewImage(string $name, string $file, string $principal): void
    {
        if ($principal !== 'session') {
            $this->json(['ok' => false, 'code' => 'forbidden', 'message' => '预览仅对已登录管理员开放'], 403);
            return;
        }
        $info = $this->configInfo($name);
        if (!$info['exists'] && $this->store->getChannel($name) === null) {
            throw new HttpError(404, "频道不存在: {$name}");
        }
        if (preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1 || $file === '.' || $file === '..') {
            throw new HttpError(403, '预览图路径不合法');
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $mimes = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (!isset($mimes[$ext])) {
            throw new HttpError(403, '不支持预览该图片类型');
        }
        $dir = $this->previewImageDirFor($name, $info);
        if ($dir === '' || !is_dir($dir)) {
            throw new HttpError(404, '暂无预览图');
        }
        $root = realpath($dir);
        $real = realpath($dir . '/' . $file);
        if ($root === false || $real === false || !is_file($real)) {
            throw new HttpError(404, '预览图不存在');
        }
        if (!str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new HttpError(403, '预览图路径越界');
        }
        $this->streamPreviewFile($real, $mimes[$ext]);
    }

    /**
     * 只读流式输出预览文件（分块读取，避免整文件进内存）；HEAD 只发头。
     */
    private function streamPreviewFile(string $file, string $mime): void
    {
        $size = (int)@filesize($file);
        header('Content-Type: ' . $mime);
        if ($size >= 0) {
            header('Content-Length: ' . $size);
        }
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            return;
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new HttpError(404, '预览文件不可用');
        }
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                break;
            }
            echo $chunk;
        }
        fclose($handle);
    }

    private function decodeQuality(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $checks = json_decode((string)($row['checks_json'] ?? '[]'), true);
        $row['checks'] = is_array($checks) ? $checks : [];
        $row['ok'] = (bool)($row['ok'] ?? false);
        unset($row['checks_json']);
        return $row;
    }

    private function forward(string $action, array $payload): array
    {
        try {
            return $this->control->request($action, $payload, $this->actor());
        } catch (ControlUnavailable $e) {
            return [
                'ok' => false,
                'code' => 'control.unavailable',
                'message' => 'transcoderd 未运行：' . $e->getMessage(),
                'status' => 503,
            ];
        }
    }

    private function respondControl(array $response): void
    {
        if (($response['ok'] ?? false) === true) {
            $this->json([
                'ok' => true,
                'request_id' => $response['request_id'] ?? null,
                'data' => $response['data'] ?? [],
            ]);
            return;
        }
        $status = (int)($response['status'] ?? $this->statusForCode((string)($response['code'] ?? '')));
        $this->json($response, $status);
    }

    private function statusForCode(string $code): int
    {
        return match ($code) {
            'unauthorized' => 401,
            'auth.invalid' => 401,
            'auth.weak' => 422,
            'channel.not_found', 'config.not_found', 'profile.not_found', 'output.not_found' => 404,
            'config.conflict', 'profile.exists', 'profile.in_use' => 409,
            'config.invalid', 'config.empty', 'config.too_large', 'channel.invalid', 'quality.unavailable', 'preflight.failed', 'profile.invalid', 'settings.invalid', 'publish.invalid', 'tools.invalid', 'tools.unavailable', 'task.invalid' => 422,
            'apikey.name_invalid', 'apikey.scope_invalid', 'apikey.expiry_invalid', 'apikey.limit' => 422,
            'apikey.revoked' => 409,
            'apikey.not_found' => 404,
            'profile.not_found', 'output.not_found', 'publish.not_found', 'task.not_found' => 404,
            'control.unavailable', 'publish.tool_missing', 'publish.site_missing' => 503,
            'settings.write_failed' => 500,
            default => 400,
        };
    }

    /**
     * 解析 JSON 请求体（无效则返回空数组，由控制面报错）。
     *
     * @return array<string,mixed>
     */
    private function jsonBody(): array
    {
        $body = (string)file_get_contents('php://input');
        if ($body === '') {
            return [];
        }
        $json = json_decode($body, true);
        return is_array($json) ? $json : [];
    }

    private function login(): void
    {
        $csrf = (string)($_POST['_csrf'] ?? '');
        if (!hash_equals((string)($_SESSION['csrf'] ?? ''), $csrf)) {
            http_response_code(400);
            $this->htmlResponse(View::login('表单已过期，请重新提交', (string)($_SESSION['csrf'] ?? '')));
            return;
        }
        $username = (string)($_POST['username'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        if ($username === '' || $password === '' || !$this->users->verify($username, $password)) {
            // 用户不存在与密码错误返回同一错误，避免用户枚举；口令不写日志。
            http_response_code(401);
            $this->htmlResponse(View::login('用户名或密码不正确', (string)($_SESSION['csrf'] ?? '')));
            return;
        }

        @session_regenerate_id(true);
        $_SESSION['auth'] = true;
        $_SESSION['user'] = $this->users->username();
        $_SESSION['auth_version'] = $this->users->authVersion();
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        $this->redirect('/admin');
    }

    /**
     * 解析当前 API 请求主体（BL-10，2026-12-30）：兼容全局令牌 > API Key > 管理员会话。
     * 显式 Bearer 凭证无效时不回落会话，统一返回 invalid，避免错误凭证被静默当登录。
     */
    private function resolvePrincipal(): string
    {
        $legacy = (string)($this->config['api']['token'] ?? '');
        $provided = '';
        $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $m) === 1) {
            $provided = trim($m[1]);
        }
        if ($provided === '' && isset($_SERVER['HTTP_X_API_TOKEN'])) {
            $provided = trim((string)$_SERVER['HTTP_X_API_TOKEN']);
        }
        if ($provided !== '') {
            if ($legacy !== '' && hash_equals($legacy, $provided)) {
                return $this->principal = 'legacy';
            }
            $id = ApiKey::parseId($provided);
            $row = $id !== null ? $this->store->getApiKey($id) : null;
            // 始终计算哈希，避免通过响应时间判断 Key 是否存在。
            $hash = ApiKey::hash($provided);
            if ($row !== null && hash_equals((string)($row['secret_hash'] ?? ''), $hash)) {
                if (ApiKey::isUsable($row)) {
                    // last_used_at 是状态写入，按约定经控制面更新；用较短超时并快速降级，
                    // 控制面不可用/无响应时不阻塞只读 API 鉴权（2026-12-30 QA）。
                    try {
                        $this->control->request('apikey.touch', ['id' => $id], 'apikey:' . $id, null, 0.2, 1);
                    } catch (\Throwable $e) {
                        // 忽略：仅影响 last_used_at 统计，不影响本次鉴权结果。
                    }
                    $this->apiKeyRow = $row;
                    return $this->principal = 'apikey';
                }
                return $this->principal = 'invalid';
            }
            return $this->principal = 'invalid';
        }
        if ($this->isAuthed()) {
            return $this->principal = 'session';
        }
        return $this->principal = 'none';
    }

    private function csrfRequestOk(): bool
    {
        $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? ''));
        return $csrf !== '' && hash_equals((string)($_SESSION['csrf'] ?? ''), $csrf);
    }

    /**
     * 旧鉴权辅助方法保留（供既有内部调用/断言）：兼容令牌、API Key、管理员会话统一判定。
     * 具体接口的授权（API Key 仅 channels:read、Key 管理仅会话）由 handleApi 单独执行。
     */
    private function authorize(bool $mutating = false): bool
    {
        $principal = $this->resolvePrincipal();
        if ($principal === 'legacy' || $principal === 'apikey') {
            return true;
        }
        if ($principal === 'session') {
            return !$mutating || $this->csrfRequestOk();
        }
        return false;
    }

    /**
     * API Key 管理接口（管理员会话 + CSRF；兼容令牌/API Key 不可管理 Key）。
     */
    private function handleApiKeyManagement(string $method, string $path, string $principal): void
    {
        // 有效 API Key 已认证但无管理权限：统一 403（与「API Key 仅可 GET channels，其它接口 403」一致）。
        if ($principal === 'apikey') {
            $this->json([
                'ok' => false,
                'code' => 'forbidden',
                'message' => '该 API Key 仅允许访问 GET /admin/api/v1/channels（只读），不能管理 API Key',
            ], 403);
            return;
        }
        if (!$this->isAuthed() || $principal !== 'session') {
            $legacy = $principal === 'legacy';
            $this->json([
                'ok' => false,
                'code' => $legacy ? 'forbidden' : 'unauthorized',
                'message' => $legacy
                    ? 'API Key 管理仅允许管理员会话操作，兼容令牌不能管理 Key'
                    : '未授权：请先登录管理台',
            ], $legacy ? 403 : 401);
            return;
        }
        $mutating = !in_array($method, ['GET', 'HEAD'], true);
        if ($mutating && !$this->csrfRequestOk()) {
            $this->json(['ok' => false, 'code' => 'csrf_invalid', 'message' => 'CSRF 校验失败，请刷新页面后重试'], 403);
            return;
        }
        if ($method === 'GET' && $path === '/api/v1/system/api-keys') {
            $keys = array_map(static fn (array $row): array => ApiKey::publicRow($row), $this->store->listApiKeys());
            $this->json(['ok' => true, 'data' => [
                'api_keys' => $keys,
                'limit' => ApiKey::MAX_KEYS,
                'active' => $this->store->countActiveApiKeys(),
                'legacy_token' => [
                    'source' => (string)($this->config['api']['token_source'] ?? ''),
                    'label' => '兼容令牌（旧全局 Token）',
                ],
            ]]);
            return;
        }
        if ($method === 'POST' && $path === '/api/v1/system/api-keys') {
            $body = $this->jsonBody();
            $payload = [
                'name' => $body['name'] ?? '',
                'scopes' => $body['scopes'] ?? ApiKey::DEFAULT_SCOPES,
                'created_by' => $this->actor(),
            ];
            foreach (['expires_in_days', 'expires_at'] as $field) {
                if (array_key_exists($field, $body)) {
                    $payload[$field] = $body[$field];
                }
            }
            // 一次性明文响应禁止缓存/历史记录。
            header('Cache-Control: no-store');
            $this->respondControl($this->forward('apikey.create', $payload));
            return;
        }
        if (preg_match('#^/api/v1/system/api-keys/([a-f0-9]{8})/(rotate|revoke)$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                throw new HttpError(405, '请使用 POST');
            }
            $body = $this->jsonBody();
            $payload = ['id' => $m[1]];
            if ($m[2] === 'rotate') {
                foreach (['expires_in_days', 'expires_at'] as $field) {
                    if (array_key_exists($field, $body)) {
                        $payload[$field] = $body[$field];
                    }
                }
                header('Cache-Control: no-store');
            }
            $this->respondControl($this->forward($m[2] === 'rotate' ? 'apikey.rotate' : 'apikey.revoke', $payload));
            return;
        }
        if (preg_match('#^/api/v1/system/api-keys/([a-f0-9]{8})$#', $path, $m) === 1) {
            if ($method !== 'DELETE') {
                throw new HttpError(405, '请使用 DELETE');
            }
            $this->respondControl($this->forward('apikey.delete', ['id' => $m[1]]));
            return;
        }
        throw new HttpError(404, '接口不存在');
    }

    /**
     * 频道列表响应（BL-10，2026-12-30）。
     *
     * 兼容令牌/管理员会话不带 view 时保持旧完整响应；view=summary 或 API Key 使用
     * 稳定 summary 投影（仅字段：name/channel_id/description/enabled/desired_state/
     * observed_state/publish{status,url,urls}/updated_at），并支持筛选、分页、按 name 排序。
     */
    private function respondChannelList(bool $forceSummary): void
    {
        $viewRaw = $_GET['view'] ?? null;
        if (is_array($viewRaw)) {
            $this->channelQueryError('view 必须是字符串');
            return;
        }
        $view = $viewRaw === null ? '' : strtolower(trim((string)$viewRaw));
        if ($view !== '' && $view !== 'summary') {
            $this->channelQueryError('view 仅支持 summary');
            return;
        }
        if (!$forceSummary && $view !== 'summary') {
            $this->json(['ok' => true, 'data' => ['channels' => $this->channelListData()['channels']]]);
            return;
        }

        $limit = 50;
        if (array_key_exists('limit', $_GET)) {
            $raw = $_GET['limit'];
            if (!is_string($raw) || !ctype_digit($raw) || (int)$raw < 1 || (int)$raw > 200) {
                $this->channelQueryError('limit 必须是 1-200 的整数');
                return;
            }
            $limit = (int)$raw;
        }
        $offset = 0;
        if (array_key_exists('offset', $_GET)) {
            $raw = $_GET['offset'];
            if (!is_string($raw) || !ctype_digit($raw) || (int)$raw > 1000000000) {
                $this->channelQueryError('offset 必须是非负整数');
                return;
            }
            $offset = (int)$raw;
        }
        $q = '';
        if (array_key_exists('q', $_GET)) {
            $raw = $_GET['q'];
            if (!is_string($raw)) {
                $this->channelQueryError('q 必须是字符串');
                return;
            }
            $q = trim($raw);
        }
        $state = '';
        if (array_key_exists('state', $_GET)) {
            $raw = $_GET['state'];
            if (!is_string($raw)) {
                $this->channelQueryError('state 必须是字符串');
                return;
            }
            $state = strtoupper(trim($raw));
            // 与 Supervisor::aggregate()/initialize 可能写入的 observed_state 保持一致（2026-12-30 QA：补 PENDING）。
            $validStates = ['RUNNING', 'STARTING', 'DEGRADED', 'FAILED', 'QUARANTINED', 'ORPHANED', 'BACKOFF', 'PENDING', 'STOPPED', 'IDLE', 'PAUSED'];
            if ($state !== '' && !in_array($state, $validStates, true)) {
                $this->channelQueryError('state 非法：' . $state);
                return;
            }
        }
        $publish = '';
        if (array_key_exists('publish', $_GET)) {
            $raw = $_GET['publish'];
            if (!is_string($raw)) {
                $this->channelQueryError('publish 必须是字符串');
                return;
            }
            $publish = strtolower(trim($raw));
            $validPublish = ['published', 'unpublished', 'publishing', 'error'];
            if ($publish !== '' && !in_array($publish, $validPublish, true)) {
                $this->channelQueryError('publish 非法：' . $publish);
                return;
            }
        }

        $channels = [];
        foreach ($this->channelListData()['channels'] as $channel) {
            if (!is_array($channel)) {
                continue;
            }
            $row = $this->channelSummaryProjection($channel);
            if ($state !== '' && $row['observed_state'] !== $state) {
                continue;
            }
            if ($publish !== '' && $row['publish']['status'] !== $publish) {
                continue;
            }
            if ($q !== '' && !$this->channelSummaryMatches($row, $q)) {
                continue;
            }
            $channels[] = $row;
        }
        usort($channels, static fn (array $a, array $b): int => strcmp((string)$a['name'], (string)$b['name']));
        $total = count($channels);
        $this->json(['ok' => true, 'data' => [
            'channels' => array_values(array_slice($channels, $offset, $limit)),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]]);
    }

    private function channelQueryError(string $message): void
    {
        $this->json(['ok' => false, 'code' => 'channels.invalid_query', 'message' => $message], 422);
    }

    /**
     * 稳定对外投影：固定字段，不含 argv/路径/日志/事件原文/凭据/内部诊断/管理台全量字段。
     *
     * @param array<string,mixed> $channel
     * @return array<string,mixed>
     */
    private function channelSummaryProjection(array $channel): array
    {
        $publish = is_array($channel['publish'] ?? null) ? $channel['publish'] : [];
        $urls = array_values(array_filter(
            (array)($publish['urls'] ?? ($channel['publish_urls'] ?? [])),
            'is_string'
        ));
        $url = trim((string)($publish['url'] ?? ''));
        if ($url === '' && $urls !== []) {
            $url = (string)$urls[0];
        }
        return [
            'name' => (string)($channel['name'] ?? ''),
            'channel_id' => (string)($channel['channel_id'] ?? ''),
            'description' => (string)($channel['description'] ?? ''),
            'enabled' => (bool)($channel['enabled'] ?? false),
            'desired_state' => (string)($channel['desired'] ?? 'off'),
            'observed_state' => (string)($channel['observed'] ?? 'STOPPED'),
            'publish' => [
                'status' => (string)($publish['status'] ?? 'unpublished'),
                'url' => $url,
                'urls' => $urls,
            ],
            'updated_at' => ApiKey::isoTime($channel['updated_at'] ?? 0),
        ];
    }

    /**
     * @param array<string,mixed> $row
     */
    private function channelSummaryMatches(array $row, string $query): bool
    {
        $needle = function_exists('mb_strtolower') ? mb_strtolower($query) : strtolower($query);
        foreach (['name', 'channel_id', 'description'] as $field) {
            $haystack = (string)($row[$field] ?? '');
            $haystack = function_exists('mb_strtolower') ? mb_strtolower($haystack) : strtolower($haystack);
            $pos = function_exists('mb_strpos') ? mb_strpos($haystack, $needle) : strpos($haystack, $needle);
            if ($pos !== false) {
                return true;
            }
        }
        return false;
    }

    private function isAuthed(): bool
    {
        if (empty($_SESSION['auth'])) {
            return false;
        }
        // 改密后 auth_version 递增，持有旧版本的会话立即失效。
        return (int)($_SESSION['auth_version'] ?? 0) === $this->users->authVersion();
    }

    private function currentUser(): string
    {
        $user = (string)($_SESSION['user'] ?? '');
        return $user !== '' ? $user : ($this->users->username() ?: 'admin');
    }

    private function actor(): string
    {
        return 'web:' . $this->currentUser();
    }

    private function startSession(): void
    {
        if (RequestPath::sessionActive()) {
            return;
        }
        session_name((string)($this->config['api']['session'] ?? 'tva_admin'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @session_start();
        if (!isset($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function context(): array
    {
        $profiles = [];
        try {
            $registry = new \Streaming\Infrastructure\ProfileRegistry((string)($this->config['paths']['encoding_params'] ?? ''));
            foreach ($registry->all() as $item) {
                $profiles[] = [
                    'name' => (string)($item['name'] ?? ''),
                    'latest' => (int)($item['latest'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $profiles = [];
        }
        return [
            'csrf' => (string)($_SESSION['csrf'] ?? ''),
            'user' => $this->currentUser(),
            'online' => $this->daemonOnline(),
            'crumb' => '',
            'sub' => '',
            'media' => (string)($this->config['paths']['media'] ?? ''),
            'profiles' => $profiles,
            'navItems' => $this->extensions?->navItems() ?? [],
            // T4-80/T4-81：内存盘探测结果（向导/系统页默认存储与提示用）。
            'tmpfs' => \Streaming\Infrastructure\TmpfsManager::detect($this->config),
            // T4-98：服务访问映射设置（向导默认输出目录/归属提示用）。
            'publishSettings' => $this->publishMappingData(),
        ];
    }

    private function daemonOnline(): bool
    {
        $lease = $this->store->leaseInfo();
        return is_array($lease) && (int)($lease['expires_at'] ?? 0) > time();
    }

    private function safeName(string $name): string
    {
        $name = trim($name);
        if (!\Streaming\Kernel\ChannelName::isValid($name)) {
            throw new HttpError(422, '频道名不合法');
        }
        return $name;
    }

    private function tvlistDir(): string
    {
        return (string)($this->config['paths']['tvlist'] ?? '');
    }

    private function tvlistPath(string $name): string
    {
        if (!\Streaming\Kernel\ChannelName::isValid($name)) {
            throw new HttpError(422, '频道名不合法');
        }
        return rtrim($this->tvlistDir(), '/\\') . DIRECTORY_SEPARATOR . $name . '.tvlist';
    }

    private function windowSeconds(string $window): int
    {
        if (preg_match('/^(\d+)([smhd])$/', $window, $m) !== 1) {
            return 86400;
        }
        $n = (int)$m[1];
        return $n * match ($m[2]) {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
            default => 3600,
        };
    }

    private function renderError(int $status, string $message): void
    {
        $message = View::publicMessage($message);
        if ($this->isApi) {
            $this->json(['ok' => false, 'code' => 'http.error', 'message' => $message], $status);
            return;
        }

        http_response_code($status);
        $body = '<div class="page-head"><div><h1 class="page-title">' . View::e($status) . '</h1><div class="page-sub">' . View::e($message) . '</div></div>'
            . '<div class="page-actions"><a class="btn btn-primary" href="/">返回总览</a></div></div>';
        $ctx = $this->context();
        $ctx['crumb'] = '错误';
        $ctx['sub'] = $message;
        $this->htmlResponse(View::layout('错误', 'dashboard', $body, $ctx), $status);
    }

    /**
     * 输出插件中间件返回的响应。
     *
     * @param array{status:int,headers?:array<string,string>,body?:string} $reply
     */
    private function sendMiddlewareReply(array $reply): void
    {
        http_response_code((int)($reply['status'] ?? 200));
        foreach ((array)($reply['headers'] ?? []) as $name => $value) {
            if (is_string($name) && $name !== '') {
                header($name . ': ' . (string)$value);
            }
        }
        echo (string)($reply['body'] ?? '');
    }

    private function htmlResponse(string $html, int $status = 200): void
    {
        $html = $this->rewriteAdminLinks($html);
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo $html;
    }

    /**
     * 管理面统一在 /admin：把视图里的站内绝对链接与表单 action 加上前缀。
     * 静态资源、兼容模式资产、/live 前缀与已带 /admin 的链接保持原样。
     */
    private function rewriteAdminLinks(string $html): string
    {
        $html = str_replace(
            ['href="/login"', 'action="/login"'],
            ['href="/admin/signin"', 'action="/admin/signin"'],
            $html
        );
        return (string)preg_replace(
            '#(href|action)="/(?!admin/|admin"|api/|assets/|legacy/assets/|live/)#',
            '$1="/admin/',
            $html
        );
    }

    private function json(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function redirect(string $location, int $status = 303): void
    {
        http_response_code($status);
        header('Location: ' . $location);
    }
}
