<?php

declare(strict_types=1);

// 运行时错误只进日志，不进 HTTP 响应体。
// Warning/Notice 一旦被 display_errors 输出，会污染 JSON、让 HTTP 状态码无法再设置，
// 并把内部路径暴露给调用方；这里无论 php.ini 怎么配都强制关闭。
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// 响应头去指纹：不暴露运行环境与版本。
header_remove('X-Powered-By');

// 把告警升级为异常：让「警告被静默吞掉、响应只缺字段」的问题在测试与日志里立刻暴露。
// @ 抑制的告警保持 PHP 原语义（error_reporting() 为 0 时交回默认处理）。
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    if (($severity & (E_WARNING | E_USER_WARNING | E_RECOVERABLE_ERROR)) !== 0) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    }
    error_log(sprintf('[php] %s in %s:%d', $message, $file, $line));
    return true;
});

require_once __DIR__ . '/Contract/Types.php';
require_once __DIR__ . '/Contract/ConfigSchema.php';
require_once __DIR__ . '/Contract/PluginInterface.php';
require_once __DIR__ . '/Contract/RequestMiddlewareInterface.php';
require_once __DIR__ . '/Contract/ActionMiddlewareInterface.php';
require_once __DIR__ . '/Contract/ControlActionProviderInterface.php';
require_once __DIR__ . '/Contract/AdminUiProviderInterface.php';
require_once __DIR__ . '/Contract/HealthContributorInterface.php';
require_once __DIR__ . '/Kernel/Edition.php';
require_once __DIR__ . '/Kernel/ChannelId.php';
require_once __DIR__ . '/Kernel/ChannelName.php';
require_once __DIR__ . '/Kernel/PublishLayout.php';
require_once __DIR__ . '/Kernel/ChannelIdResolver.php';
require_once __DIR__ . '/Kernel/ExtensionRegistry.php';
require_once __DIR__ . '/Kernel/PluginTrust.php';
require_once __DIR__ . '/Kernel/PluginInstaller.php';
require_once __DIR__ . '/Kernel/CapabilityIndex.php';
require_once __DIR__ . '/Kernel/CapabilityProbe.php';
require_once __DIR__ . '/Kernel/EncoderCatalog.php';
require_once __DIR__ . '/Kernel/ApiToken.php';
require_once __DIR__ . '/Kernel/ApiKey.php';
require_once __DIR__ . '/Kernel/ApiOpenApi.php';
require_once __DIR__ . '/Kernel/HookRunner.php';
require_once __DIR__ . '/Kernel/StreamTools.php';
require_once __DIR__ . '/Kernel/SourceProbe.php';
require_once __DIR__ . '/Kernel/SourceManager.php';
require_once __DIR__ . '/Kernel/DoctorReport.php';
require_once __DIR__ . '/Kernel/OrphanScanner.php';
require_once __DIR__ . '/Kernel/OrphanReclaimer.php';
require_once __DIR__ . '/Kernel/DiagnosticsBundle.php';
require_once __DIR__ . '/Kernel/ConfigLoader.php';
require_once __DIR__ . '/Kernel/ConfigValidator.php';
require_once __DIR__ . '/Kernel/PluginRegistry.php';
require_once __DIR__ . '/Kernel/Planner.php';
require_once __DIR__ . '/Kernel/PreflightRunner.php';
require_once __DIR__ . '/Infrastructure/ProfileRegistry.php';
require_once __DIR__ . '/Infrastructure/Migrator.php';
require_once __DIR__ . '/Infrastructure/StateStore.php';
require_once __DIR__ . '/Infrastructure/LogCleaner.php';
require_once __DIR__ . '/Infrastructure/StorageGuard.php';
require_once __DIR__ . '/Infrastructure/TmpfsManager.php';
require_once __DIR__ . '/Infrastructure/CleanupManager.php';
require_once __DIR__ . '/Infrastructure/ProcessIdentity.php';
require_once __DIR__ . '/Infrastructure/ProcessHandle.php';
require_once __DIR__ . '/Infrastructure/ProcessBackend.php';
require_once __DIR__ . '/Kernel/Supervisor.php';
require_once __DIR__ . '/Kernel/Lifecycle.php';
require_once __DIR__ . '/Kernel/ActivityWatcher.php';
require_once __DIR__ . '/Kernel/ReconcileEngine.php';
require_once __DIR__ . '/Kernel/HealthEngine.php';
require_once __DIR__ . '/Kernel/QualityEvaluator.php';
require_once __DIR__ . '/Kernel/IncidentRecorder.php';
require_once __DIR__ . '/Kernel/RunOutput.php';
require_once __DIR__ . '/Kernel/AlertEvaluator.php';
require_once __DIR__ . '/Kernel/QualityProbe.php';
require_once __DIR__ . '/Kernel/QualityEngine.php';
require_once __DIR__ . '/Kernel/ErrorCodes.php';
require_once __DIR__ . '/Kernel/StreamSummary.php';
require_once __DIR__ . '/Kernel/PreviewPaths.php';
require_once __DIR__ . '/Kernel/StreamHistoryCollector.php';
require_once __DIR__ . '/Kernel/HostSampler.php';
require_once __DIR__ . '/Kernel/HostSeries.php';
require_once __DIR__ . '/Kernel/AccessRule.php';
require_once __DIR__ . '/Kernel/PublishRegistry.php';
require_once __DIR__ . '/Kernel/PublishProbe.php';
require_once __DIR__ . '/Kernel/PublishFragment.php';
require_once __DIR__ . '/Kernel/PublishTls.php';
require_once __DIR__ . '/Kernel/PublishSettings.php';
require_once __DIR__ . '/Kernel/PublishMapping.php';
require_once __DIR__ . '/Kernel/PublishStaticViews.php';
require_once __DIR__ . '/Kernel/PublishAccessSync.php';
require_once __DIR__ . '/Kernel/PublishEntryBuilder.php';
require_once __DIR__ . '/Kernel/PublishFinalizer.php';
require_once __DIR__ . '/Kernel/Scheduler.php';
require_once __DIR__ . '/Plugin/Transcode/Schema.php';
require_once __DIR__ . '/Plugin/Transcode/Plugin.php';
require_once __DIR__ . '/Control/ControlClient.php';
require_once __DIR__ . '/Control/ControlServer.php';
require_once __DIR__ . '/Http/AdminUserStore.php';
require_once __DIR__ . '/Http/ApiKeys.php';
require_once __DIR__ . '/Http/RequestPath.php';
require_once __DIR__ . '/Http/PublicMessageSanitizer.php';
require_once __DIR__ . '/Http/View.php';
require_once __DIR__ . '/Http/LegacyView.php';
require_once __DIR__ . '/Http/HttpKernel.php';
require_once __DIR__ . '/Kernel/App.php';

// 扩展插件（不随社区包发布）：目录存在时按 PSR-4 自动加载。
$tvaPluginRoot = dirname(__DIR__) . '/plugins/premium';
if (is_dir($tvaPluginRoot . '/src')) {
    spl_autoload_register(static function (string $class) use ($tvaPluginRoot): void {
        $prefix = 'Streaming\\Premium\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $rel = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = $tvaPluginRoot . '/src/' . $rel . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}