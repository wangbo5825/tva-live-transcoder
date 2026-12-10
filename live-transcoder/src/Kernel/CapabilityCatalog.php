<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 商用能力目录（仅元数据，不含任何实现）。
 *
 * 社区版把这些能力置灰并提示升级；商用插件通过 CapabilityProviderInterface
 * 注册同名键后变为 available。core 只认键名，不依赖插件类。
 */
final class CapabilityCatalog
{
    /** 键 => [名称, 位置, 升级提示] */
    public const ITEMS = [
        'gpu' => ['GPU 硬件编码', '编码参数 / 厂商与编码器', '商用版支持 NVIDIA、AMD、Intel 硬件编码'],
        'abr' => ['ABR 多码率', '频道 / 输出档位', '商用版支持多档位主从与自适应切换'],
        'multi_input' => ['多输入与故障切换', '频道 / 输入', '商用版支持多路输入与顺序重试'],
        'watermark_image' => ['图片与动态水印', '编码参数 / 水印', '商用版支持图片、动态与多水印混排'],
        'publish_modes' => ['发布模式与访问策略', '服务访问', '商用版支持根路径兼容、独立端口与 CIDR 策略'],
        'hooks' => ['运行期钩子', '频道 / 钩子', '商用版支持启动前后与停止钩子'],
        'quality_history' => ['质量历史与故障快照', '监控', '商用版保留长期质量历史与故障快照'],
        'batch' => ['批量操作', '频道', '商用版支持批量切换版本与启停'],
        'compat_access' => ['兼容模式与权限', '菜单', '商用版提供兼容模式、访问策略与角色权限'],
    ];

    /** 默认全部为 locked；由插件注册后覆盖。 */
    public const DEFAULT_STATE = 'locked';

    /**
     * @param list<string> $available 插件注册的可用能力键
     * @return array<string, array{name:string,location:string,upgrade_text:string,state:string}>
     */
    public static function states(array $available = []): array
    {
        $available = array_fill_keys(array_map('strval', $available), true);
        $rows = [];
        foreach (self::ITEMS as $key => [$name, $location, $upgrade]) {
            $rows[$key] = [
                'name' => $name,
                'location' => $location,
                'upgrade_text' => $upgrade,
                'state' => isset($available[$key]) ? 'available' : self::DEFAULT_STATE,
            ];
        }
        return $rows;
    }
}