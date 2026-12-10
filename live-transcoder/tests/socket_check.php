<?php
$p = sys_get_temp_dir() . '/tva-sock-' . getmypid() . '.sock';
$s = @stream_socket_server('unix://' . $p, $e, $m);
var_dump((bool)$s, $e, $m);
if ($s) {
    fclose($s);
    @unlink($p);
}
