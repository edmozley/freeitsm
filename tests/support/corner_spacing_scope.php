<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Corner and spacing tokens (#544, point 2) - what counts as a literal radius or
 * spacing value, and how one on the scale is swapped for its token. Shared by
 * scripts/tokenise_corners_spacing.php (the converter) and
 * tests/corner-spacing-guard.php (the guard), so the two never disagree.
 *
 * The scales live in assets/css/theme.css. The approved pattern keeps the value as
 * the var() fallback, so a page without theme.css shows exactly what it did:
 *
 *     border-radius: var(--radius-lg, 8px);
 *     padding: var(--space-2, 8px) var(--space-3, 12px);
 *
 * The files are the font-size tokens' (fontSizeScopeFiles(): everything a browser
 * renders, never an email body), and the same lines stay literal (TinyMCE's
 * content_style, email-style inline HTML).
 *
 * Counted: a px value at the top level of a radius, padding, margin or gap
 * declaration. Not counted: 0px, values inside var() / calc() / other functions,
 * and non-px units (%, em, rem, auto).
 *
 * @wiki UI-Style-Guide
 */
require_once __DIR__ . '/font_size_scope.php';

/** px => token for corners (theme.css --radius-*). */
const RADIUS_TOKENS = [
    4   => '--radius-sm',
    6   => '--radius-md',
    8   => '--radius-lg',
    10  => '--radius-xl',
    999 => '--radius-pill',
];

/** px => token for spacing (theme.css --space-*; there is no --space-7). */
const SPACE_TOKENS = [
    4  => '--space-1',
    8  => '--space-2',
    12 => '--space-3',
    16 => '--space-4',
    20 => '--space-5',
    24 => '--space-6',
    32 => '--space-8',
];

/**
 * A radius, padding, margin or gap declaration: 1 = property, 2 = the colon and its
 * spacing, 3 = the value up to ; } a quote, < > or the end of the line.
 * (?<![\w-]) keeps grid-gap, scroll-margin and scroll-padding out.
 */
const CORNER_SPACING_DECL_RE = '/(?<![\w-])(border(?:-(?:top|bottom|start|end)-(?:left|right|start|end))?-radius|(?:padding|margin)(?:-(?:top|right|bottom|left|inline|block)(?:-(?:start|end))?)?|(?:row-|column-)?gap)(\s*:\s*)([^;{}"\'`<>\r\n]*)/i';

/** 'radius' or 'spacing' for a property name. */
function cornerSpacingKind(string $prop): string
{
    return stripos($prop, 'radius') !== false ? 'radius' : 'spacing';
}

/**
 * Walk a declaration value and call $fn for every px literal at the top level (not
 * inside a function such as var() or calc()). $fn gets the number as written
 * (e.g. "8", "-8", "8.5") and returns the replacement text, or null to keep it.
 * Returns the rewritten value.
 */
function cornerSpacingWalk(string $value, callable $fn): string
{
    $out = ''; $depth = 0; $n = strlen($value); $i = 0;
    while ($i < $n) {
        $c = $value[$i];
        if ($c === '(') { $depth++; $out .= $c; $i++; continue; }
        if ($c === ')') { $depth = max(0, $depth - 1); $out .= $c; $i++; continue; }
        if ($depth === 0 && preg_match('/\G(-?\d+(?:\.\d+)?)px(?![\w-])/A', $value, $m, 0, $i)
            && ($i === 0 || !preg_match('/[\w.#-]/', $value[$i - 1]))) {
            $rep = $fn($m[1]);
            $out .= $rep ?? $m[0];
            $i += strlen($m[0]);
            continue;
        }
        $out .= $c; $i++;
    }
    return $out;
}

/** Is this one of the lines that must keep literal values? */
function cornerSpacingLineIsExempt(string $line, string $rel): bool
{
    return fontSizeLineIsExempt($line, $rel, 0);
}

/**
 * Count the literal radius and spacing values in a file's text.
 * @return array{radius:int, spacing:int}
 */
function cornerSpacingLiteralCount(string $text, string $rel): array
{
    $count = ['radius' => 0, 'spacing' => 0];
    foreach (preg_split('/\R/', $text) as $line) {
        if (!preg_match_all(CORNER_SPACING_DECL_RE, $line, $all, PREG_SET_ORDER)) continue;
        if (cornerSpacingLineIsExempt($line, $rel)) continue;
        foreach ($all as $m) {
            $kind = cornerSpacingKind($m[1]);
            cornerSpacingWalk($m[3], function (string $num) use (&$count, $kind) {
                if ((float)$num != 0.0) $count[$kind]++;
                return null;
            });
        }
    }
    return $count;
}

/**
 * Swap every value on the scale in one line for its token (old value as the
 * fallback). Negative values and values between the steps stay as they are.
 * $swaps counts what changed; $left counts what stayed, per kind and value.
 */
function cornerSpacingTokeniseLine(string $line, string $rel, int &$swaps, array &$left): string
{
    if (cornerSpacingLineIsExempt($line, $rel)) return $line;
    return preg_replace_callback(CORNER_SPACING_DECL_RE, function ($m) use (&$swaps, &$left) {
        $kind = cornerSpacingKind($m[1]);
        $tokens = $kind === 'radius' ? RADIUS_TOKENS : SPACE_TOKENS;
        $value = cornerSpacingWalk($m[3], function (string $num) use ($tokens, $kind, &$swaps, &$left) {
            if ((float)$num == 0.0) return null;
            if (ctype_digit($num) && isset($tokens[(int)$num])) {
                $swaps++;
                return 'var(' . $tokens[(int)$num] . ', ' . $num . 'px)';
            }
            $left[$kind][$num . 'px'] = ($left[$kind][$num . 'px'] ?? 0) + 1;
            return null;
        });
        return $m[1] . $m[2] . $value;
    }, $line);
}
