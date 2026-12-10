<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 编码器/厂商目录（T4-40）。
 *
 * 页面只显示友好名（如 NVIDIA (NVENC)），参数 JSON 里存短值；编码器下拉的选项
 * 来自 ffmpeg 能力清单，并给出 verified / detected / absent 三态：
 * - verified：软件编码器，能力清单里有即可直接用；
 * - detected：硬件编码器在能力清单里，但设备是否真的可用要等真实转码验证（T4-49）；
 * - absent：能力清单里没有，选项置灰。
 *
 * 硬件厂商还要叠加设备级判定（T4-49）：编码器清单里有名字，但机器上没有对应设备时
 * 一律判 absent，UI 置灰；只有设备与编码器都在、且未真实转码验证过，才是 detected。
 *
 * 设备探测只读本地文件（/sys、/dev、PATH），不调用外部命令。
 */
final class EncoderCatalog
{
    /** 厂商短值 => 友好名。短值写入参数 JSON。 */
    public const VENDORS = [
        'cpu' => 'CPU（软件编码）',
        'nvidia' => 'NVIDIA (NVENC)',
        'amd-amf' => 'AMD (AMF)',
        'amd-vaapi' => 'AMD (VAAPI)',
        'intel-qsv' => 'Intel (QSV)',
        'intel-vaapi' => 'Intel (VAAPI)',
        'vaapi' => 'VAAPI（通用）',
        'apple-videotoolbox' => 'Apple (VideoToolbox)',
    ];

    /** 视频编码器 => [厂商短值, 页面显示名]。 */
    public const VIDEO_ENCODERS = [
        'libx264' => ['cpu', 'H.264（x264）'],
        'libx265' => ['cpu', 'H.265（x265）'],
        'libsvtav1' => ['cpu', 'AV1（SVT-AV1）'],
        'libvpx-vp9' => ['cpu', 'VP9（libvpx）'],
        'h264_nvenc' => ['nvidia', 'H.264（NVENC）'],
        'hevc_nvenc' => ['nvidia', 'H.265（NVENC）'],
        'av1_nvenc' => ['nvidia', 'AV1（NVENC）'],
        'h264_amf' => ['amd-amf', 'H.264（AMF）'],
        'hevc_amf' => ['amd-amf', 'H.265（AMF）'],
        'av1_amf' => ['amd-amf', 'AV1（AMF）'],
        'h264_vaapi' => ['vaapi', 'H.264（VAAPI）'],
        'hevc_vaapi' => ['vaapi', 'H.265（VAAPI）'],
        'av1_vaapi' => ['vaapi', 'AV1（VAAPI）'],
        'h264_qsv' => ['intel-qsv', 'H.264（QSV）'],
        'hevc_qsv' => ['intel-qsv', 'H.265（QSV）'],
        'av1_qsv' => ['intel-qsv', 'AV1（QSV）'],
        'h264_videotoolbox' => ['apple-videotoolbox', 'H.264（VideoToolbox）'],
        'hevc_videotoolbox' => ['apple-videotoolbox', 'H.265（VideoToolbox）'],
    ];

    /** 音频编码器 => [厂商短值, 页面显示名]。 */
    public const AUDIO_ENCODERS = [
        'aac' => ['cpu', 'AAC'],
        'libmp3lame' => ['cpu', 'MP3（LAME）'],
        'mp2' => ['cpu', 'MP2'],
        'libopus' => ['cpu', 'Opus'],
        'ac3' => ['cpu', 'AC3'],
    ];

    private const X264_PRESETS = ['ultrafast', 'superfast', 'veryfast', 'faster', 'fast', 'medium', 'slow', 'slower', 'veryslow'];
    private const NVENC_PRESETS = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7'];
    /** 编码器族：决定 preset 合法值、CQ 参数写法与 x264/x265 参数开关。 */
    private const FAMILIES = [
        'libx264' => 'x264',
        'libx265' => 'x265',
        'libsvtav1' => 'svtav1',
        'libvpx-vp9' => 'vpx',
        'h264_nvenc' => 'nvenc',
        'hevc_nvenc' => 'nvenc',
        'av1_nvenc' => 'nvenc',
        'h264_amf' => 'amf',
        'hevc_amf' => 'amf',
        'av1_amf' => 'amf',
        'h264_vaapi' => 'vaapi',
        'hevc_vaapi' => 'vaapi',
        'av1_vaapi' => 'vaapi',
        'h264_qsv' => 'qsv',
        'hevc_qsv' => 'qsv',
        'av1_qsv' => 'qsv',
        'h264_videotoolbox' => 'videotoolbox',
        'hevc_videotoolbox' => 'videotoolbox',
    ];

    /** 合法 H.264/H.265 profile 与 level，用于保存前校验。 */
    private const PROFILES = ['baseline', 'main', 'high', 'high10', 'high422', 'high444', 'constrained-baseline'];

    /** 厂商 => 需要的设备类别（T4-49）。cpu 不在此表。 */
    private const VENDOR_DEVICE = [
        'nvidia' => 'nvidia',
        'amd-amf' => 'amd',
        'amd-vaapi' => 'dri',
        'intel-qsv' => 'intel',
        'intel-vaapi' => 'dri',
        'vaapi' => 'dri',
        'apple-videotoolbox' => 'apple',
    ];

    /** @var array<string,bool>|null 设备探测结果缓存（daemon 长驻，避免每次渲染都扫 /sys）。 */
    private static ?array $deviceCache = null;

    /**
     * 设备级探测：本地文件系统 + PATH，不执行外部命令。
     *
     * @return array<string,bool> dri/nvidia/amd/intel/vaapi/apple
     */
    public static function deviceProbe(bool $refresh = false): array
    {
        if (self::$deviceCache !== null && !$refresh) {
            return self::$deviceCache;
        }
        // PCI vendor id：10de NVIDIA、1002 AMD、8086 Intel。
        $pci = [];
        foreach (glob('/sys/bus/pci/devices/*/vendor') ?: [] as $file) {
            $id = strtolower(trim((string)@file_get_contents($file)));
            if ($id !== '') {
                $pci[$id] = true;
            }
        }
        $which = static function (string $bin): bool {
            foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir) {
                if ($dir !== '' && @is_executable(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $bin)) {
                    return true;
                }
            }
            return false;
        };
        $dri = is_dir('/dev/dri');
        $result = [
            'dri' => $dri,
            'nvidia' => isset($pci['0x10de']) || $which('nvidia-smi'),
            'amd' => isset($pci['0x1002']) || $which('rocm-smi'),
            'intel' => isset($pci['0x8086']),
            // 通用 VAAPI：有 /dev/dri 或 vainfo 即认为存在可用的 VAAPI 设备。
            'vaapi' => $dri || $which('vainfo'),
            'apple' => PHP_OS_FAMILY === 'Darwin',
        ];
        return self::$deviceCache = $result;
    }

    /**
     * 该厂商在这台机器上是否有可用设备。
     *
     * @param array<string,bool> $devices
     */
    public static function vendorDeviceAvailable(string $vendor, array $devices): bool
    {
        $kind = self::VENDOR_DEVICE[self::normalizeVendor($vendor)] ?? null;
        if ($kind === null) {
            return true;
        }
        return (bool)($devices[$kind] ?? false);
    }

    public static function normalizeVendor(string $vendor): string
    {
        $vendor = strtolower(trim($vendor));
        return match ($vendor) {
            '', 'none' => 'cpu',
            'qsv' => 'intel-qsv',
            'videotoolbox' => 'apple-videotoolbox',
            default => $vendor,
        };
    }

    public static function vendorLabel(string $vendor): string
    {
        $normalized = self::normalizeVendor($vendor);
        return self::VENDORS[$normalized] ?? $vendor;
    }

    public static function family(string $codec): string
    {
        if ($codec === 'copy' || $codec === '') {
            return 'copy';
        }
        return self::FAMILIES[$codec] ?? 'other';
    }

    /**
     * 各厂商的三态与编码器数量。
     *
     * @return list<array{value:string,label:string,state:string,encoders:int,reason:string}>
     */
    public static function vendors(?CapabilityIndex $capabilities, ?array $devices = null): array
    {
        $available = $capabilities !== null && $capabilities->available;
        $devices ??= self::deviceProbe();
        $rows = [];
        foreach (self::VENDORS as $value => $label) {
            $encoders = 0;
            foreach (self::VIDEO_ENCODERS as $codec => [$vendor]) {
                if ($vendor === $value && $available && $capabilities->hasEncoder($codec)) {
                    $encoders++;
                }
            }
            if (!$available) {
                $state = 'unknown';
                $reason = '未能读取编码器清单，选项逻辑不可用';
            } elseif ($value === 'cpu') {
                $state = $encoders > 0 ? 'verified' : 'absent';
                $reason = $encoders > 0 ? '' : '当前转码组件不含软件编码器';
            } elseif ($encoders === 0) {
                $state = 'absent';
                $reason = '当前转码组件不含该厂商编码器';
            } elseif (!self::vendorDeviceAvailable($value, $devices)) {
                // T4-49：清单里有编码器但机器上没有对应设备，必须不可选，不能算 detected。
                $state = 'absent';
                $reason = '当前机器未检测到该厂商的 GPU 设备';
            } else {
                $state = 'detected';
                $reason = '检测到设备与编码器，尚未实测转码';
            }
            $rows[] = ['value' => $value, 'label' => $label, 'state' => $state, 'encoders' => $encoders, 'reason' => $reason];
        }
        return $rows;
    }

    /**
     * 视频编码器选项（带三态）。
     *
     * @return list<array{value:string,label:string,vendor:string,vendorLabel:string,state:string,reason:string,presets:list<string>}>
     */
    public static function videoEncoders(?CapabilityIndex $capabilities, ?array $devices = null): array
    {
        $available = $capabilities !== null && $capabilities->available;
        $devices ??= self::deviceProbe();
        $rows = [];
        foreach (self::VIDEO_ENCODERS as $codec => [$vendor, $label]) {
            $present = $available && $capabilities->hasEncoder($codec);
            if (!$available) {
                $state = 'unknown';
            } elseif (!$present) {
                $state = 'absent';
            } elseif ($vendor === 'cpu') {
                $state = 'verified';
            } elseif (self::vendorDeviceAvailable($vendor, $devices)) {
                $state = 'detected';
            } else {
                // 编码器在清单里，但机器上没有对应设备：不可选（T4-49）。
                $state = 'absent';
            }
            $rows[] = [
                'value' => $codec,
                'label' => $label,
                'vendor' => $vendor,
                'vendorLabel' => self::vendorLabel($vendor),
                'state' => $state,
                'reason' => match (true) {
                    !$available => '未能读取编码器清单',
                    $state === 'verified' => '',
                    $state === 'detected' => '检测到设备与编码器，尚未实测转码',
                    $present => '当前机器未检测到该厂商的 GPU 设备',
                    default => '当前机器没有该编码器',
                },
                'presets' => self::presetsFor($codec),
            ];
        }
        return $rows;
    }

    /**
     * 音频编码器选项。
     *
     * @return list<array{value:string,label:string,state:string,reason:string}>
     */
    public static function audioEncoders(?CapabilityIndex $capabilities): array
    {
        $available = $capabilities !== null && $capabilities->available;
        $rows = [];
        foreach (self::AUDIO_ENCODERS as $codec => [$vendor, $label]) {
            $present = $available && $capabilities->hasEncoder($codec);
            $state = !$available ? 'unknown' : ($present ? 'verified' : 'absent');
            $rows[] = [
                'value' => $codec,
                'label' => $label,
                'state' => $state,
                'reason' => match ($state) {
                    'absent' => '当前机器没有该编码器',
                    'unknown' => '未能读取编码器清单',
                    default => '',
                },
            ];
        }
        return $rows;
    }

    /**
     * @return list<string>
     */
    public static function presetsFor(string $codec): array
    {
        return match (self::family($codec)) {
            'x264', 'x265' => self::X264_PRESETS,
            'nvenc' => self::NVENC_PRESETS,
            default => [],
        };
    }

    /**
     * 校验 preset；返回 null 表示该编码器不限制（没有 preset 概念）。
     */
    public static function presetValid(string $codec, string $preset): ?bool
    {
        $allowed = self::presetsFor($codec);
        if ($allowed === []) {
            return null;
        }
        return in_array($preset, $allowed, true);
    }

    public static function profileValid(string $profile): bool
    {
        return in_array(strtolower($profile), self::PROFILES, true);
    }

    public static function levelValid(string $level): bool
    {
        return preg_match('/^\d(?:\.\d)?$/', $level) === 1;
    }

    /**
     * 码控方式。
     *
     * @return list<array{value:string,label:string}>
     */
    public static function rateControls(): array
    {
        return [
            ['value' => 'bitrate', 'label' => '固定码率（CBR 近似）'],
            ['value' => 'cbr', 'label' => 'CBR（恒定码率）'],
            ['value' => 'vbr', 'label' => 'VBR（平均码率 + 上限）'],
            ['value' => 'crf', 'label' => 'CRF（恒定质量）'],
            ['value' => 'cq', 'label' => 'CQ（恒定质量，硬件编码）'],
        ];
    }

    /**
     * x264/x265 专用参数开关名；其它编码器返回 null。
     */
    public static function x264ParamsOption(string $codec): ?string
    {
        return match (self::family($codec)) {
            'x264' => '-x264-params',
            'x265' => '-x265-params',
            default => null,
        };
    }
}
