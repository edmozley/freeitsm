<?php
/**
 * Only standalone, matched fences are code. Keep in step with note-images.js.
 * No general Markdown processing: the rest of a ticket note is still plain text.
 * The editor lengthens the fence if the command itself contains backticks.
 */
const NOTE_CODE_BLOCK_RE = '/^(`{3,})([a-zA-Z0-9_+#.-]*)[ \t]*\r?\n(.*?)^\1[ \t]*(?=\r?$)/ms';

/**
 * Apply note-specific processing only to prose. When no code renderer is
 * supplied, return the original fenced blocks byte for byte (mail and storage).
 */
function noteMapParts(string $text, callable $prose, ?callable $code = null): string
{
    $count = preg_match_all(NOTE_CODE_BLOCK_RE, $text, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    if ($count === false) {
        throw new RuntimeException('Could not read the code blocks in this note.');
    }
    if (!$count) return $prose($text);

    $out = '';
    $last = 0;
    foreach ($blocks as $block) {
        [$raw, $at] = $block[0];
        $out .= $prose(substr($text, $last, $at - $last));
        // The delimiter owns one newline, not any blank lines in the command.
        $out .= $code ? $code(preg_replace('/\r?\n\z/', '', $block[3][0])) : $raw;
        $last = $at + strlen($raw);
    }
    return $out . $prose(substr($text, $last));
}

/** Commands can contain literal image markers or examples of Knowledge URLs. */
function noteProse(string $text): string
{
    return noteMapParts($text, fn($part) => $part, fn($part) => '');
}
