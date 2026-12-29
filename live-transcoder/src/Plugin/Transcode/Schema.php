<?php

declare(strict_types=1);

namespace Streaming\Plugin\Transcode;

use Streaming\Contract\ConfigField;
use Streaming\Contract\ConfigSchema;

final class Schema
{
    public static function build(): ConfigSchema
    {
        return new ConfigSchema([
            new ConfigField('enabled', 'bool', false, false, null, null, null, null, '启用', 'general'),
            // T4-85：可选描述（≤200 字，仅展示，不参与计划与配置摘要）。
            new ConfigField('description', 'string', '', false, null, null, null, null, '描述', 'general'),
            new ConfigField('inputs', 'array', [], true, null, null, null, null, '输入源', 'input'),
            new ConfigField('outputs', 'array', [], true, null, null, null, null, '输出', 'output'),
            new ConfigField('execution.mode', 'enum', 'encode-unit', false, ['per-output', 'encode-unit', 'single-process'], null, null, null, '执行模式', 'output'),
            new ConfigField('gpu.mode', 'enum', 'auto', false, ['auto', 'off', 'force'], null, null, null, 'GPU 策略', 'transcode'),
            new ConfigField('gpu.vendor', 'enum', 'none', false, ['none', 'nvidia', 'qsv', 'vaapi', 'videotoolbox'], null, null, null, 'GPU 厂商', 'transcode'),
            new ConfigField('lifecycle.restartInterval', 'string', 'off', false, null, null, null, '/^(off|\d+[smhd])$/', '定期重启', 'resilience'),
            new ConfigField('lifecycle.restartJitter', 'string', '5m', false, null, null, null, '/^\d+[smhd]$/', '重启抖动', 'resilience'),
            // T6-02 按需转码：默认关闭；空闲超时支持 30s/10m 这类写法。
            new ConfigField('lifecycle.onDemand', 'enum', 'off', false, ['off', 'on'], null, null, null, '按需转码', 'resilience'),
            new ConfigField('lifecycle.idleTimeout', 'string', '5m', false, null, null, null, '/^\d+[smhd]$/', '空闲超时', 'resilience'),
            new ConfigField('quality.enabled', 'bool', false, false, null, null, null, null, '深度质量检查', 'quality'),
            new ConfigField('quality.interval', 'string', '300s', false, null, null, null, '/^\d+[smhd]$/', '质量检查间隔', 'quality'),
            new ConfigField('preview.enabled', 'bool', false, false, null, null, null, null, '预览图', 'preview'),
            // T4-82：预览图目录（可选）；内存输出默认落磁盘 <paths.media>/preview/<频道ID>。
            new ConfigField('preview.path', 'string', '', false, null, null, null, null, '预览目录', 'preview'),
            new ConfigField('preview.interval', 'string', '60s', false, null, null, null, '/^\d+[smhd]$/', '预览间隔', 'preview'),
            new ConfigField('preview.retention', 'string', '6h', false, null, null, null, '/^(off|0|\d+[smhd])$/', '预览保留', 'preview'),
            new ConfigField('preview.size', 'string', '320x180', false, null, null, null, '/^\d+x\d+$/', '预览尺寸', 'preview'),
            new ConfigField('preview.format', 'enum', 'jpg', false, ['jpg', 'png', 'webp'], null, null, null, '预览格式', 'preview'),
            new ConfigField('storage.type', 'enum', 'disk', false, ['disk', 'tmpfs'], null, null, null, '存储类型', 'storage'),
            // T4-46：内存盘（tmpfs）存储根目录与保留期；tmpfs 必须设置 storage.maxBytes>0。
            new ConfigField('storage.root', 'string', '', false, null, null, null, null, '存储根目录', 'storage'),
            new ConfigField('storage.maxBytes', 'int', 0, false, null, 0, null, null, '存储配额', 'storage'),
            new ConfigField('storage.maxAge', 'string', '0', false, null, null, null, '/^(off|0|\d+[smhd])$/', '存储保留期', 'storage'),
            // T6-04：雪碧图周期刷新（默认 off；运行期按周期重跑 BATCH，不堆积）。
            new ConfigField('sprite.refresh', 'string', 'off', false, null, null, null, '/^(off|\d+[smhd])$/', '雪碧图刷新', 'preview'),
            // T4-77：输出记录设置（频道级覆盖全局）；inherit 表示继承全局 log_ffmpeg_level / log_ffmpeg_full。
            new ConfigField('log.ffmpegLevel', 'enum', 'inherit', false, ['inherit', 'error', 'warning', 'info', 'verbose', 'debug', 'trace'], null, null, null, '转码日志级别', 'log'),
            new ConfigField('log.fullOutput', 'enum', 'inherit', false, ['inherit', 'true', 'false'], null, null, null, '保存完整输出', 'log'),
            // 2026-12-25：频道级发布策略。auto=保存/改发布路径后自动创建发布入口并应用映射；none=只处理，不发布。
            new ConfigField('publish.policy', 'enum', 'auto', false, ['auto', 'none'], null, null, null, '发布策略', 'output'),
            new ConfigField('health.stallTimeout', 'int', 10, false, null, 1, 300, null, 'stall 阈值（秒）', 'resilience'),
        ]);
    }
}
