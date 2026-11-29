<?php
/** Тесты docs/skill-md: форма SKILL.md, метаданные копии и CHANGELOG. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$skill = (string)file_get_contents($root . '/SKILL.md');
check(preg_match('~\A---\n(.*?)\n---\n~s', $skill, $m) === 1, 'skill-md: frontmatter');
$fm = [];
foreach (preg_split('~\n~', $m[1] ?? '') as $line) {
    if (preg_match('~^([a-z_]+):\s*(.*)$~', $line, $k)) {
        $fm[$k[1]] = trim($k[2], " \t\"'");
    }
}
check(preg_match('~^[a-z0-9]+(-[a-z0-9]+)*$~', $fm['name'] ?? '') === 1 && strlen($fm['name'] ?? '') <= 64, 'skill-md: name');
check(($fm['name'] ?? '') === basename($root), 'skill-md: имя папки = name');
check(strlen($fm['description'] ?? '') > 0 && strlen($fm['description'] ?? '') <= 1024, 'skill-md: description');
check(($fm['license'] ?? '') === 'MIT', 'skill-md: license');
check(preg_match('~^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $fm['package'] ?? '') === 1, 'skill-md: package');
check(preg_match('~^\d+\.\d+\.\d+$~', $fm['version'] ?? '') === 1, 'skill-md: version');
check(preg_match('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC$~', $fm['updated'] ?? '') === 1, 'skill-md: updated');
check(preg_match('~^[0-9a-f]{64}$~', $fm['hash'] ?? '') === 1, 'skill-md: hash');
check(count(file($root . '/SKILL.md', FILE_IGNORE_NEW_LINES)) <= 500, 'skill-md: до 500 строк');
foreach (['Когда использовать', 'Как использовать', 'Результат', 'Правила для агента'] as $h) {
    check(preg_match('~^## ' . preg_quote($h, '~') . '$~m', $skill) === 1, "skill-md: раздел {$h}");
}
preg_match_all('~```(?:bash|sh)\n(.*?)```~s', $skill, $blocks);
$cmdLines = 0;
foreach ($blocks[1] as $block) {
    foreach (preg_split('~\n~', $block) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_contains($line, 'scripts/')) {
            $cmdLines++;
            check(preg_match('~^php <skill-dir>/scripts/[a-z-]+\.php~', $line) === 1, "skill-md: команда через <skill-dir>: {$line}");
        }
    }
}
check($cmdLines >= 6, 'skill-md: не меньше 6 примеров команд');
check(substr_count($skill, '`<skill-dir>` — каталог этого SKILL.md, подставь его в команду') === 1, 'skill-md: пояснение плейсхолдера');
$docs = ['SKILL.md', 'README.md', 'AGENTS.md', 'CHANGELOG.md'];
foreach (glob($root . '/references/*.md') ?: [] as $f) {
    $docs[] = substr($f, strlen($root) + 1);
}
foreach ($docs as $doc) {
    check(is_file($root . '/' . $doc), "skill-md: есть {$doc}");
    if (is_file($root . '/' . $doc)) {
        check(preg_match('~(/home/|/Users/|/var/www/)~', (string)file_get_contents($root . '/' . $doc)) === 0, "skill-md: личных путей нет в {$doc}");
    }
}
check(is_file($root . '/data/cbr_map.sqlite'), 'skill-md: общий снимок data/cbr_map.sqlite включён');
$gitignore = (string)file_get_contents($root . '/.gitignore');
check(!in_array('data/cbr_map.sqlite', array_map('trim', explode("\n", $gitignore)), true), 'skill-md: карта не закрыта .gitignore');
$chlog = (string)file_get_contents($root . '/CHANGELOG.md');
check(preg_match('~^## (\d+\.\d+\.\d+) — (\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC)\n\nhash: ([0-9a-f]{64})\n~m', $chlog, $top) === 1, 'skill-md: верхняя запись CHANGELOG');
preg_match_all('~^## (\d+\.\d+\.\d+) — (\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC)$~m', $chlog, $entries, PREG_SET_ORDER);
check(($entries[0][1] ?? '') === ($fm['version'] ?? '') && ($entries[0][2] ?? '') === ($fm['updated'] ?? ''), 'skill-md: version/updated = CHANGELOG');
check(str_contains($chlog, 'hash: ' . ($fm['hash'] ?? 'x')), 'skill-md: hash = CHANGELOG');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($it as $f) {
    $path = $f->getPathname();
    if ($f->isFile() && !str_contains($path, '/.git/') && !str_contains($path, '/data/')) {
        $files[] = $path;
    }
}
sort($files);
$blob = '';
foreach ($files as $path) {
    $blob .= preg_replace('~^hash: .*$~m', 'hash: package', (string)file_get_contents($path));
}
check(hash('sha256', $blob) === ($fm['hash'] ?? ''), 'skill-md: hash содержимого (пересчитай через skill-creator/scripts/hash.php --write)');
testFinish('docs/skill-md');
