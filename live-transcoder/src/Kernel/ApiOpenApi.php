<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 系统 API 的 OpenAPI 3 描述（BL-10，2026-12-30）。
 *
 * 只描述稳定对外契约：频道列表 summary 投影、健康检查与 OpenAPI 端点自身；
 * 不含真实域名、密钥或内部管理台完整响应字段。
 */
final class ApiOpenApi
{
    /**
     * @return array<string,mixed>
     */
    public static function build(string $version, string $sessionName = 'tva_admin'): array
    {
        $stateEnum = ['RUNNING', 'STARTING', 'DEGRADED', 'FAILED', 'QUARANTINED', 'ORPHANED', 'BACKOFF', 'PENDING', 'STOPPED', 'IDLE', 'PAUSED'];
        $publishEnum = ['published', 'unpublished', 'publishing', 'error'];

        return [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'TVATA Live Transcoder API',
                'version' => $version,
                'description' => '频道列表只读 API。本描述中的 /channels 响应 schema 是稳定 summary 契约（view=summary 或 API Key 访问）。认证支持三种方式：Authorization: Bearer（API Key 或兼容令牌）、X-API-Token 头（API Key/兼容令牌）、管理员登录会话 Cookie（写操作需 CSRF）。使用 API Key（scope=channels:read）时仅可访问 GET /channels 且固定返回 summary；兼容令牌与管理员会话不带 view 时返回旧版完整响应（legacy，仅为兼容保留，不在本 schema 中描述）。',
            ],
            'servers' => [
                ['url' => '/admin/api/v1', 'description' => '管理端口上的主 API 路径（18100 HTTP / 18443 HTTPS 缺省）'],
                ['url' => '/api/v1', 'description' => '兼容别名（旧调用方），行为与 /admin/api/v1 相同'],
            ],
            // 三种认证方式任选其一（OR）：Bearer、X-API-Token 头、管理员会话 Cookie。
            'security' => [['bearerAuth' => []], ['apiKeyAuth' => []], ['cookieAuth' => []]],
            'paths' => [
                '/health' => [
                    'get' => [
                        'summary' => '健康检查（公开，无需认证）',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => '服务健康'],
                            '503' => ['description' => '状态库异常或守护进程未运行'],
                        ],
                    ],
                ],
                '/openapi.json' => [
                    'get' => [
                        'summary' => '本 OpenAPI 描述（公开，无需认证）',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => 'OpenAPI 3 JSON', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                        ],
                    ],
                ],
                '/channels' => [
                    'get' => [
                        'summary' => '频道列表（稳定 summary 投影）',
                        'description' => '按 name 升序稳定排序。本接口的 200 响应 schema 仅描述稳定 summary 契约：API Key（channels:read）固定返回 summary 投影；兼容令牌/管理员会话带 view=summary 时同样返回该投影。兼容令牌/管理员会话不带 view 时返回旧版完整响应（legacy），该响应不在本 schema 中描述、字段不保证稳定；筛选与分页参数仅在 view=summary（或 API Key）时生效。',
                        'parameters' => [
                            ['name' => 'view', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['summary']], 'description' => '稳定对外投影；当前仅支持 summary'],
                            ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50], 'description' => '每页条数，默认 50，最大 200'],
                            ['name' => 'offset', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 0, 'default' => 0], 'description' => '偏移量'],
                            ['name' => 'q', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => '按 name / channel_id / description 子串筛选（不区分大小写）'],
                            ['name' => 'state', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => $stateEnum], 'description' => '按 observed_state 过滤'],
                            ['name' => 'publish', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => $publishEnum], 'description' => '按 publish.status 过滤'],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => '频道列表（稳定 summary 契约；legacy 完整响应未在本 schema 描述）',
                                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ChannelListResponse']]],
                            ],
                            '401' => ['description' => '未认证或凭证无效', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]],
                            '403' => ['description' => '该 API Key 无此接口权限（仅允许 GET /channels）', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]],
                            '422' => ['description' => '查询参数非法', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]],
                        ],
                    ],
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => '`Authorization: Bearer <API Key 或兼容令牌>`。API Key 通过管理台「API 与集成」页创建，明文仅显示一次。',
                    ],
                    'apiKeyAuth' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-API-Token',
                        'description' => '与 Bearer 等价的替代头：`X-API-Token: <API Key 或兼容令牌>`。',
                    ],
                    'cookieAuth' => [
                        'type' => 'apiKey',
                        'in' => 'cookie',
                        'name' => $sessionName,
                        'description' => '管理员登录后的会话 Cookie（缺省名 tva_admin）；写操作需附加 X-CSRF-Token 或 _csrf。',
                    ],
                ],
                'schemas' => [
                    'ChannelPublish' => [
                        'type' => 'object',
                        'properties' => [
                            'status' => ['type' => 'string', 'enum' => $publishEnum],
                            'url' => ['type' => 'string', 'description' => '首个发布 URL；未发布时为空串'],
                            'urls' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                    'ChannelSummary' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'channel_id' => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                            'enabled' => ['type' => 'boolean'],
                            'desired_state' => ['type' => 'string', 'description' => 'on / off'],
                            'observed_state' => ['type' => 'string', 'enum' => $stateEnum],
                            'publish' => ['$ref' => '#/components/schemas/ChannelPublish'],
                            'updated_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => 'UTC ISO 8601；未知时为 null'],
                        ],
                    ],
                    'ChannelListResponse' => [
                        'type' => 'object',
                        'description' => '稳定 summary 列表契约（view=summary 或 API Key）；旧版完整响应（legacy）不在本 schema 描述。',
                        'properties' => [
                            'ok' => ['type' => 'boolean', 'enum' => [true]],
                            'data' => [
                                'type' => 'object',
                                'properties' => [
                                    'channels' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ChannelSummary']],
                                    'total' => ['type' => 'integer', 'description' => '过滤后的总条数'],
                                    'limit' => ['type' => 'integer'],
                                    'offset' => ['type' => 'integer'],
                                ],
                            ],
                        ],
                    ],
                    'Error' => [
                        'type' => 'object',
                        'properties' => [
                            'ok' => ['type' => 'boolean', 'enum' => [false]],
                            'code' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
