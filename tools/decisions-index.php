<?php

declare(strict_types=1);

// The decisions register's index (docs/design/decisions-index.md): one row per
// entry of docs/design/decisions.md with its section, title, status and the
// latest date it names, so the register can be found in without reading all
// of it. The index is generated from the register and never edited by hand.
//
//   php tools/decisions-index.php           writes the index
//   php tools/decisions-index.php --check   exits 1 when the index is not what
//                                           the register makes, or when a file
//                                           cites an entry by a title that no
//                                           longer exists
//
// A citation is `decisions.md` (or a Markdown link to it) followed by a quoted
// title, as comments and docs write it: decisions.md, a comma, the title in double quotes. The
// quote may run over comment lines. It resolves when it is an entry's title or
// section's name, or the start of one ending at a word, quotes of either kind
// read alike. It reads nothing in server/src: the register's own text is the
// specification of what exists.

const DECISIONS_REGISTER = 'docs/design/decisions.md';
const DECISIONS_INDEX = 'docs/design/decisions-index.md';

/**
 * Every entry of the register: a top-level bullet whose text starts in bold,
 * under a section heading (the status legend above the first section is not an
 * entry).
 *
 * @return list<array{section: string, title: string, status: string, date: string, was: list<string>}>
 */
function decisionsEntries(string $register): array
{
    $entries = [];
    $section = null;
    foreach (preg_split('/\r?\n/', $register) as $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $section = trim($m[1]);
            continue;
        }
        if ($section === null || !preg_match('/^- \*\*(.+?)\*\*(.*)$/', $line, $m)) {
            continue;
        }
        $title = decisionsTitle($m[1]);
        $rest = $m[2];
        $status = '';
        if (preg_match('/\bStatus: (.*)$/', $rest, $s)) {
            $status = decisionsFirstSentence($s[1]);
            if (mb_strlen($status) > 160) {
                // Long statuses carry their history; the index shows how they start.
                $status = rtrim((string) preg_replace('/\s+\S*$/u', '', mb_substr($status, 0, 160)), ' ,;:(') . ' ...';
            }
        }
        preg_match_all('/\b(20\d\d-\d\d-\d\d)\b/', $line, $d);
        $dates = $d[1];
        rsort($dates);
        preg_match_all('/was titled ["“]([^"”]+)["”]/', $rest, $w);
        $entries[] = [
            'section' => $section,
            'title' => $title,
            'status' => $status,
            'date' => $dates[0] ?? '',
            'was' => array_map('decisionsTitle', $w[1]),
        ];
    }
    return $entries;
}

function decisionsTitle(string $bold): string
{
    return rtrim(trim((string) preg_replace('/\s+/', ' ', $bold)), '.,:;');
}

/** The status up to its first full stop outside brackets and quotes, as the entry writes it. */
function decisionsFirstSentence(string $text): string
{
    $depth = 0;
    $quoted = false;
    $len = strlen($text);
    for ($i = 0; $i < $len; $i++) {
        $c = $text[$i];
        if ($c === '(' || $c === '[') {
            $depth++;
        } elseif (($c === ')' || $c === ']') && $depth > 0) {
            $depth--;
        } elseif ($c === '"') {
            $quoted = !$quoted;
        } elseif ($c === '.' && $depth === 0 && !$quoted && ($i + 1 === $len || $text[$i + 1] === ' ')) {
            return substr($text, 0, $i);
        }
    }
    return rtrim($text, '.');
}

function decisionsIndex(string $register): string
{
    $cell = static fn(string $s): string => $s === '' ? ' ' : str_replace('|', '\|', $s);
    $out = "# Decisions Index\n\n";
    $out .= 'Generated from [the register](decisions.md) by `php tools/decisions-index.php`; never edit it by hand. '
        . 'One row per entry, in the register\'s order: its section, its title (search the register for it), its status as the entry gives it (the first 160 characters of a longer one), and the latest date the entry names. '
        . "The database suite's `decisions-index` test fails when this file is not what the register makes, and when a comment or doc cites an entry by a title the register no longer has.\n\n";
    $out .= "| Section | Title | Status | Latest date |\n|---|---|---|---|\n";
    foreach (decisionsEntries($register) as $e) {
        $out .= '| ' . $cell($e['section']) . ' | ' . $cell($e['title']) . ' | ' . $cell($e['status']) . ' | ' . $cell($e['date']) . " |\n";
    }
    return $out;
}

function decisionsCompare(string $s): string
{
    return strtolower(trim((string) preg_replace('/\s+/', ' ', str_replace(['"', '“', '”', '‘', '’'], "'", $s)), " .,:;"));
}

/**
 * Every citation by title in the given files, with what it resolves to.
 *
 * @param array<string, string> $files path => contents
 * @return list<array{file: string, cited: string, resolves: bool, renamedTo: ?string}>
 */
function decisionsCitations(string $register, array $files): array
{
    $known = [];
    $former = [];
    foreach (decisionsEntries($register) as $e) {
        $known[] = decisionsCompare($e['title']);
        foreach ($e['was'] as $old) {
            $former[decisionsCompare($old)] = $e['title'];
        }
    }
    preg_match_all('/^## (.+)$/m', $register, $sections);
    foreach ($sections[1] as $s) {
        $known[] = decisionsCompare($s);
    }
    $found = [];
    foreach ($files as $path => $text) {
        if (!str_contains($text, 'decisions.md')) {
            continue;
        }
        // A quote that runs over comment lines is read as one line.
        $joined = (string) preg_replace('/[ \t]*\r?\n[ \t]*(?:\*(?![*\/])|\/\/+|#(?![#!]))?[ \t]*/', ' ', $text);
        preg_match_all('/decisions\.md(?:#[^\s)\]]*)?(?:\]\([^)]*\)|\))?[,:]?[ \t]*["“]([^"”\n]{3,400})["”]/u', $joined, $m);
        foreach ($m[1] as $cited) {
            $c = decisionsCompare($cited);
            $ok = false;
            foreach ($known as $k) {
                if ($k === $c || (str_starts_with($k, $c) && preg_match('/^\W/u', substr($k, strlen($c))) === 1)) {
                    $ok = true;
                    break;
                }
            }
            $found[] = ['file' => $path, 'cited' => trim($cited), 'resolves' => $ok, 'renamedTo' => $ok ? null : ($former[$c] ?? null)];
        }
    }
    return $found;
}

/** @return array<string, string> every tracked text file but the register and its index */
function decisionsTrackedFiles(string $root): array
{
    // A checkout asks git. A tree with no history (the snapshot a deploy
    // tests, made by git archive) holds the tracked files and the installed
    // PHP libraries only, so there the tracked files are every file outside
    // server/vendor.
    // The same where git is there and will not answer: CI's container runs
    // as another account than the one that owns the checkout, and git
    // refuses to list for it.
    $paths = file_exists($root . '/.git')
        ? array_filter(explode("\0", (string) shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -z 2>/dev/null')))
        : [];
    if ($paths === []) {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->isFile() && !str_starts_with($path, 'server/vendor/') && !str_starts_with($path, '.git/')) {
                $paths[] = $path;
            }
        }
    }
    $files = [];
    foreach ($paths as $path) {
        if ($path === DECISIONS_REGISTER || $path === DECISIONS_INDEX || !is_file($root . '/' . $path)) {
            continue;
        }
        if (preg_match('/\.(png|jpe?g|gif|webp|ico|zip|gz|woff2?|ttf|pdf|sig|lock)$/i', $path) || str_starts_with($path, 'web/vendor/')) {
            continue;
        }
        $files[$path] = (string) file_get_contents($root . '/' . $path);
    }
    return $files;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $root = dirname(__DIR__);
    $register = (string) file_get_contents($root . '/' . DECISIONS_REGISTER);
    $index = decisionsIndex($register);
    if (!in_array('--check', $argv, true)) {
        file_put_contents($root . '/' . DECISIONS_INDEX, $index);
        echo 'wrote ' . DECISIONS_INDEX . ': ' . count(decisionsEntries($register)) . " entries\n";
        exit(0);
    }
    $fail = 0;
    if ((string) @file_get_contents($root . '/' . DECISIONS_INDEX) !== $index) {
        echo DECISIONS_INDEX . " is out of date: run php tools/decisions-index.php\n";
        $fail = 1;
    }
    foreach (decisionsCitations($register, decisionsTrackedFiles($root)) as $c) {
        if (!$c['resolves']) {
            echo $c['file'] . ': cites "' . $c['cited'] . '", which is no entry' . ($c['renamedTo'] !== null ? ' (renamed "' . $c['renamedTo'] . '")' : '') . "\n";
            $fail = 1;
        }
    }
    exit($fail);
}
