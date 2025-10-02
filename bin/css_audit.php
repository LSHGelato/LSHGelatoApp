#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * CSS coverage audit
 * Usage:
 *   php bin/css_audit.php --css=assets/app.css --src=app,public
 */

if (php_sapi_name() !== 'cli') {
  fwrite(STDERR, "Run me from the command line.\n");
  exit(1);
}

$opt = getopt('', ['css:', 'src:']);
$cssFile = $opt['css'] ?? 'assets/app.css';
$srcArg  = $opt['src'] ?? 'app,public';

$srcRoots = array_values(array_filter(array_map('trim', preg_split('/[,:]/', $srcArg))));
if (!is_file($cssFile)) {
  fwrite(STDERR, "CSS file not found: {$cssFile}\n");
  exit(2);
}
foreach ($srcRoots as $r) {
  if (!is_dir($r)) {
    fwrite(STDERR, "Source dir not found: {$r}\n");
    exit(3);
  }
}

function collectMarkupClasses(array $roots): array {
  $classes = [];
  $exts = ['php','phtml','html','htm','svg'];
  foreach ($roots as $root) {
    $it = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
      $ext = strtolower(pathinfo((string)$f, PATHINFO_EXTENSION));
      if (!in_array($ext, $exts, true)) continue;

      $txt = @file_get_contents((string)$f);
      if (!is_string($txt)) continue;

      // class="a b" or class='a b'
      if (preg_match_all('/class\s*=\s*([\'"])(.*?)\1/si', $txt, $m)) {
        foreach ($m[2] as $list) {
          foreach (preg_split('/\s+/', (string)$list, -1, PREG_SPLIT_NO_EMPTY) as $c) {
            $c = preg_replace('/[^a-zA-Z0-9_-]/', '', $c);
            if ($c !== '') $classes[$c] = true;
          }
        }
      }
    }
  }
  $out = array_keys($classes);
  sort($out, SORT_NATURAL);
  return $out;
}

function collectCssClasses(string $cssFile): array {
  $css = (string)file_get_contents($cssFile);
  // strip comments to avoid braces inside comments confusing the parser
  $css = preg_replace('~/\*.*?\*/~s', '', $css) ?? $css;

  // 1) Pull only selector blocks (text before "{") so we don't scan declarations.
  preg_match_all('/([^{]+)\{/', $css, $selMatches);

  // 2) From selectors, collect class tokens:
  //    - allow chained classes like ".icon-btn.edit"
  //    - ignore numeric tokens like ".25rem"
  $bucket = [];
  foreach ($selMatches[1] as $selector) {
    if (preg_match_all('/\.(?!\d)([A-Za-z_-][A-Za-z0-9_-]*)/', $selector, $m2)) {
      foreach ($m2[1] as $c) { $bucket[$c] = true; }
    }
  }

  $classes = array_keys($bucket);
  sort($classes, SORT_NATURAL);
  return $classes;
}

$used = collectMarkupClasses($srcRoots);
$defined = collectCssClasses($cssFile);

$missing = array_values(array_diff($used, $defined));
$unused  = array_values(array_diff($defined, $used));

echo "CSS Audit\n";
echo "---------\n";
echo "CSS file:      {$cssFile}\n";
echo "Source paths:  " . implode(', ', $srcRoots) . "\n\n";

echo "Classes used in markup:  " . count($used) . "\n";
echo "Classes defined in CSS:  " . count($defined) . "\n\n";

echo "❗ Missing in CSS (" . count($missing) . ")\n";
foreach ($missing as $c) echo "  - {$c}\n";
echo "\n";

echo "ℹ️  Defined but unused (" . count($unused) . ")\n";
foreach ($unused as $c) echo "  - {$c}\n";
echo "\n";

if (count($missing) > 0) exit(10); // non-zero to fail CI if desired
