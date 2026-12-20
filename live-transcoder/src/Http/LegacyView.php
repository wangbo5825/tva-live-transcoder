<?php

declare(strict_types=1);

namespace Streaming\Http;

/**
 * 兼容模式（旧版绿色界面）视图。
 *
 * 约束：
 * - 文案仅英文，错误提示也用英文短句。
 * - 复用从 old/.../op/html/images 复制来的静态资产（public/legacy/assets）。
 * - 不展示 argv / digest / 内部路径；日志页只给日志文本。
 */
final class LegacyView
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string,string> $ctx
     */
    public static function layout(string $title, string $body, array $ctx = []): string
    {
        $user = self::e($ctx['user'] ?? 'admin');
        return '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . self::e($title) . ' - TVA Streaming System</title>
<link rel="stylesheet" href="/legacy/assets/style.css" type="text/css">
</head>
<body>
<div id="page" align="center">
  <div id="toppage">
    <div id="date"><div class="smalltext" style="padding:13px;"><strong>Legacy Console</strong></div></div>
    <div id="topbar"></div>
  </div>
  <div id="header">
    <div class="titletext" id="logo">
      <div class="logotext" style="margin:24px"><span class="orangelogotext">TVA</span></div>
    </div>
    <div id="pagetitle">
      <div id="title" class="titletext" align="right">Cache Management Console</div>
    </div>
  </div>
  <div id="content">
    <div id="menu">
      <div align="right" style="width:189px; height:8px;"><img src="/legacy/assets/mnu_topshadow.gif" width="189" height="8" alt=""></div>
      <div id="linksmenu" align="center">
        <a href="/">Home/New UI</a>
        <a href="/legacy">All Channels List</a>
        <a href="/legacy/add">Add New Channel</a>
      </div>
      <div align="right" style="width:189px; height:8px;"><img src="/legacy/assets/mnu_bottomshadow.gif" width="189" height="8" alt=""></div>
    </div>
    <div id="contenttext">
      <div class="bodytext" style="padding:12px;" align="justify">' . $body . '</div>
    </div>
  </div>
  <div id="footer" class="smallgraytext" align="center">Signed in as ' . $user . '</div>
</div>
<script>
(function () {
  document.querySelectorAll("form[data-confirm]").forEach(function (form) {
    form.addEventListener("submit", function (event) {
      if (!window.confirm(form.getAttribute("data-confirm"))) event.preventDefault();
    });
  });
})();
</script>
</body>
</html>';
    }

    public static function statusLabel(string $state): string
    {
        return match (strtoupper($state)) {
            'RUNNING' => 'Running',
            'STARTING' => 'Starting',
            'DEGRADED' => 'Degraded',
            'FAILED' => 'Failed',
            'QUARANTINED' => 'Quarantined',
            'BACKOFF' => 'Backoff',
            'PENDING' => 'Waiting',
            'ORPHANED' => 'Orphaned',
            'STOPPED' => 'Stopped',
            default => $state === '' ? 'Unknown' : $state,
        };
    }

    /**
     * @param list<array<string,mixed>> $channels
     * @param array<string,string> $ctx
     */
    public static function list(array $channels, string $notice, array $ctx): string
    {
        $noticeHtml = $notice !== '' ? '<div class="bodytext"><strong>' . self::e($notice) . '</strong></div><hr />' : '';
        $rows = '';
        $index = 0;
        foreach ($channels as $channel) {
            $index++;
            $name = (string)($channel['name'] ?? '');
            $status = self::statusLabel((string)($channel['observed'] ?? 'STOPPED'));
            $outputs = is_array($channel['outputs'] ?? null) ? $channel['outputs'] : [];
            $outputText = [];
            foreach ($outputs as $output) {
                if (!is_array($output)) {
                    continue;
                }
                $type = (string)($output['type'] ?? '');
                $outputText[] = $type !== '' ? $type : (string)($output['name'] ?? '');
            }
            $nameAttr = self::e($name);
            $rows .= '<tr>'
                . '<td>' . $index . '</td>'
                . '<td><strong>' . $nameAttr . '</strong></td>'
                . '<td>' . self::e((string)($channel['type'] ?? '')) . '</td>'
                . '<td>' . self::e($status) . '</td>'
                . '<td>' . self::e(\Streaming\Kernel\RunOutput::sanitizeText((string)($channel['source'] ?? ''))) . '</td>'
                . '<td>' . self::e(implode(' / ', $outputText)) . '</td>'
                . '<td nowrap>'
                . '<form method="post" action="/legacy/start/' . rawurlencode($name) . '" style="display:inline" data-csrf="1"><input type="hidden" name="_csrf" value="' . self::e($ctx['csrf'] ?? '') . '"><button type="submit">Start</button></form> '
                . '<form method="post" action="/legacy/stop/' . rawurlencode($name) . '" style="display:inline" data-csrf="1"><input type="hidden" name="_csrf" value="' . self::e($ctx['csrf'] ?? '') . '"><button type="submit">Stop</button></form> '
                . '<a href="/legacy/logs/' . rawurlencode($name) . '">Log</a> '
                . '<a href="/legacy/edit/' . rawurlencode($name) . '">Edit</a> '
                . '<form method="post" action="/legacy/del/' . rawurlencode($name) . '" style="display:inline" data-csrf="1" data-confirm="Delete channel ' . $nameAttr . '? It will be archived."><input type="hidden" name="_csrf" value="' . self::e($ctx['csrf'] ?? '') . '"><button type="submit">Del</button></form>'
                . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7">No channels yet. Use Add New Channel.</td></tr>';
        }

        $body = $noticeHtml
            . '<div class="bodytext" style="margin-bottom:6px">'
            . '<form method="post" action="/legacy/startall" style="display:inline" data-csrf="1"><input type="hidden" name="_csrf" value="' . self::e($ctx['csrf'] ?? '') . '"><button type="submit">Start All Channels</button></form> '
            . '<form method="post" action="/legacy/stopall" style="display:inline" data-csrf="1" data-confirm="Stop all channels?"><input type="hidden" name="_csrf" value="' . self::e($ctx['csrf'] ?? '') . '"><button type="submit">Stop All Channels</button></form> '
            . '<a href="/legacy">Refresh</a>'
            . '</div>'
            . '<table cellspacing="8" cellpadding="2" border="0">'
            . '<tr><td><strong>No</strong></td><td><strong>Channel</strong></td><td><strong>Type</strong></td>'
            . '<td><strong>Status</strong></td><td><strong>Source</strong></td><td><strong>Output</strong></td>'
            . '<td><strong>Operation</strong></td></tr>'
            . $rows
            . '</table>';

        return self::layout('Channels', $body, $ctx);
    }

    /**
     * @param array<string,string> $ctx
     */
    public static function addForm(string $notice, string $name, string $raw, array $ctx): string
    {
        $errorHtml = $notice !== '' ? '<div class="bodytext"><strong>' . self::e($notice) . '</strong></div><hr />' : '';
        $body = $errorHtml
            . '<form method="post" action="/legacy/add" data-csrf="1">'
            . '<input type="hidden" name="_csrf" value="' . self::e($ctx['csrf'] ?? '') . '">'
            . '<table cellspacing="6">'
            . '<tr><td>Channel Name:</td><td><input type="text" name="name" value="' . self::e($name) . '" size="32"></td></tr>'
            . '<tr><td valign="top">TVLIST:</td><td><textarea name="raw" rows="18" cols="80" spellcheck="false">' . self::e($raw) . '</textarea></td></tr>'
            . '<tr><td></td><td><button type="submit">Save Channel</button> <a href="/legacy">Back</a></td></tr>'
            . '</table></form>';
        return self::layout('Add New Channel', $body, $ctx);
    }

    /**
     * @param array<string,string> $ctx
     */
    public static function editForm(string $name, string $raw, string $digest, string $notice, array $ctx): string
    {
        $errorHtml = $notice !== '' ? '<div class="bodytext"><strong>' . self::e($notice) . '</strong></div><hr />' : '';
        $body = $errorHtml
            . '<form method="post" action="/legacy/edit/' . rawurlencode($name) . '" data-csrf="1">'
            . '<input type="hidden" name="_csrf" value="' . self::e($ctx['csrf'] ?? '') . '">'
            . '<input type="hidden" name="' . self::e(ApiKeys::IF_DIGEST) . '" value="' . self::e($digest) . '">'
            . '<table cellspacing="6">'
            . '<tr><td>Channel:</td><td><strong>' . self::e($name) . '</strong></td></tr>'
            . '<tr><td valign="top">TVLIST:</td><td><textarea name="raw" rows="18" cols="80" spellcheck="false">' . self::e($raw) . '</textarea></td></tr>'
            . '<tr><td></td><td><button type="submit">Save Channel</button> <a href="/legacy">Back</a></td></tr>'
            . '</table></form>';
        return self::layout('Edit Channel', $body, $ctx);
    }

    /**
     * @param array<string,string> $ctx
     */
    public static function logs(string $name, string $text, array $ctx): string
    {
        $body = '<div class="bodytext"><strong>Logs: ' . self::e($name) . '</strong> <a href="/legacy">Back</a></div><hr />'
            . '<pre style="font-size:11px;white-space:pre-wrap;word-break:break-all;max-height:520px;overflow:auto;">'
            . self::e($text) . '</pre>';
        return self::layout('Logs', $body, $ctx);
    }

    /**
     * @param array<string,string> $ctx
     */
    public static function message(string $title, string $text, array $ctx): string
    {
        $body = '<div class="bodytext"><strong>' . self::e($title) . '</strong><br /><br />' . self::e($text)
            . '<br /><br /><a href="/legacy">Back</a></div>';
        return self::layout($title, $body, $ctx);
    }
}
