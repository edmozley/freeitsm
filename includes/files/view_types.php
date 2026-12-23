<?php
/**
 * The file types FreeITSM hands to a browser AS THEMSELVES when showing a file in the
 * viewer (assets/js/files-viewer.js), so <img>, <video>, <audio> and pdf.js can use them.
 * Everything else goes out as application/octet-stream - the viewer still fetches those
 * bytes (Word, Excel, text, zip) and draws them itself.
 *
 * Shared by the Files module (api/files/view.php) and anything else that serves a stored
 * document into the same viewer - Purchase orders' documents (discussion #603) - so there
 * is one list, not two that drift apart.
 *
 * TRAP: SVG is deliberately NOT here - an SVG can carry script. Never add it, or any HTML
 * type, without serving it from a separate origin.
 */
if (!defined('FILES_VIEW_INLINE_TYPES')) {
    define('FILES_VIEW_INLINE_TYPES', [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'ogv' => 'video/ogg',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'flac' => 'audio/flac',
        'pdf' => 'application/pdf',
    ]);
}
