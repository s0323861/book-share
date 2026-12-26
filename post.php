<?php
declare(strict_types=1);

$logFile = __DIR__ . '/data/posts.jsonl';
$id = (string)($_GET['id'] ?? '');
$post = null;

$allPosts = [];
if (file_exists($logFile)) {
    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (is_array($row) && !empty($row['id'])) {
            $allPosts[] = $row;
            if ($id !== '' && (string)$row['id'] === $id) {
                $post = $row;
            }
        }
    }
}

function resolveDisplayCover(array $item, string $dummyPath): string
{
    if (!empty($item['local_cover']) && is_file(__DIR__ . '/' . $item['local_cover'])) {
        return (string)$item['local_cover'];
    }
    if (!empty($item['cover_url'])) {
        return (string)$item['cover_url'];
    }
    return $dummyPath;
}

$recentPosts = [];
foreach (array_reverse($allPosts) as $row) {
    if ((string)$row['id'] === $id) {
        continue;
    }
    $recentPosts[] = $row;
    if (count($recentPosts) >= 6) {
        break;
    }
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
$baseUrl = $scheme . '://' . $host . ($baseDir === '' ? '' : $baseDir);

$pageTitle = $post ? ('「' . $post['title'] . '」' . $post['author']) : '投稿が見つかりません';
$description = $post ? $post['post_text'] : '指定された読了記録は存在しません。';

$dummyPath = 'dummy.png';
$dummyUrl  = $baseUrl . '/' . $dummyPath;
$ogImage = $dummyUrl;
$displayCover = $dummyPath;
$hasRealCover = false;

if ($post) {
    if (!empty($post['local_cover']) && is_file(__DIR__ . '/' . $post['local_cover'])) {
        $ogImage = $baseUrl . '/' . ltrim($post['local_cover'], '/');
        $displayCover = $post['local_cover'];
        $hasRealCover = true;
    } elseif (!empty($post['cover_url'])) {
        $ogImage = $post['cover_url'];
        $displayCover = $post['cover_url'];
        $hasRealCover = true;
    }
}

$twitterCard = $hasRealCover ? 'summary_large_image' : 'summary';
$shareUrl = $baseUrl . '/post.php?id=' . urlencode($id);
?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($pageTitle) ?> | 読了シェアメーカーくん</title>
  <link rel="icon" href="favicon.ico" sizes="256x256">
  <meta name="description" content="<?= h($description) ?>">
  <meta property="og:type" content="article">
  <meta property="og:title" content="<?= h($pageTitle) ?>">
  <meta property="og:description" content="<?= h($description) ?>">
  <meta property="og:url" content="<?= h($shareUrl) ?>">
  <meta property="og:image" content="<?= h($ogImage) ?>">
  <meta name="twitter:card" content="<?= h($twitterCard) ?>">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <script src="https://kit.fontawesome.com/0284d9f4ee.js" crossorigin="anonymous"></script>
  <style>
    body {
      background-color: #f4f6f9;
      background-image: radial-gradient(#cbd5e1 1px, transparent 1px);
      background-size: 22px 22px;
    }
    .book-card {
      border: 0;
      border-radius: 1.25rem;
      overflow: hidden;
      box-shadow: 0 18px 40px rgba(15, 23, 42, 0.08);
    }
    .book-accent-bar {
      height: 6px;
      background: linear-gradient(90deg, #0284c7, #0ea5e9, #38bdf8);
    }
    .cover-frame {
      width: 100%;
      max-width: 172px;
      aspect-ratio: 3 / 4;
      border-radius: 0.75rem;
      overflow: hidden;
      background: #eef2f6;
      box-shadow: 0 10px 24px rgba(15, 23, 42, 0.14);
    }
    .cover-frame img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }
    .quote-box {
      position: relative;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-left: 4px solid #0284c7;
      border-radius: 0.75rem;
    }
    .shelf-card {
      border: 0;
      border-radius: 0.9rem;
      overflow: hidden;
      background: #fff;
      box-shadow: 0 8px 20px rgba(15, 23, 42, 0.06);
      transition: transform 0.15s ease, box-shadow 0.15s ease;
    }
    .shelf-card:hover {
      transform: translateY(-3px);
      box-shadow: 0 12px 24px rgba(15, 23, 42, 0.11);
    }
    .shelf-cover {
      width: 100%;
      aspect-ratio: 3 / 4;
      object-fit: cover;
      background: #eef2f6;
      display: block;
    }
  </style>
</head>
<body class="bg-light d-flex flex-column min-vh-100">
<nav class="navbar navbar-expand-lg bg-white border-bottom mb-4">
  <div class="container-fluid">
    <span class="navbar-brand mb-0 h1"><i class="fa-solid fa-share-nodes"></i> 読了シェアメーカーくん</span>
  </div>
</nav>

<main class="container flex-grow-1 py-3 py-md-5" style="max-width: 760px;">
  <div class="card book-card bg-white">
    <div class="book-accent-bar"></div>
    <div class="card-body p-4 p-md-5">
      <?php if (!$post): ?>
        <div class="text-center py-4">
          <h1 class="h5 fw-bold mb-2">投稿が見つかりませんでした</h1>
          <p class="text-muted mb-0">指定された読了記録は削除されたか、存在しません。</p>
        </div>
      <?php else: ?>
        <div class="row g-4 align-items-center">
          <div class="col-12 col-sm-auto d-flex justify-content-center">
            <div class="cover-frame">
              <img
                src="<?= h($displayCover) ?>"
                alt="<?= h((string)$post['title']) ?>"
                onerror="this.onerror=null;this.src='<?= h($dummyPath) ?>';"
              >
            </div>
          </div>

          <div class="col-12 col-sm">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
              <span class="badge text-bg-info-subtle text-info-emphasis border border-info-subtle">
                <i class="fa-solid fa-book-open me-1"></i>読了記録
              </span>
              <span class="text-muted small">
                <i class="fa-regular fa-clock me-1"></i><?= h((string)$post['created_at']) ?>
              </span>
            </div>

            <h1 class="h3 fw-bold mb-1"><?= h((string)$post['title']) ?></h1>
            <?php if (!empty($post['author'])): ?>
              <div class="text-secondary mb-3">
                <i class="fa-solid fa-pen-nib me-1 small"></i><?= h((string)$post['author']) ?>
              </div>
            <?php endif; ?>

            <div class="quote-box p-3 mb-3">
              <div class="small text-primary mb-1">
                <i class="fa-solid fa-quote-left me-1"></i>ひとこと感想
              </div>
              <p class="mb-0 fs-6 lh-base">
                <?= h(!empty($post['comment']) ? (string)$post['comment'] : (string)$post['post_text']) ?>
              </p>
            </div>

            <?php if (!empty($post['isbn'])): ?>
              <?php
                $isbnClean = preg_replace('/[^0-9Xx]/', '', (string)$post['isbn']) ?? '';
                $calilUrl = 'https://calil.jp/book/' . urlencode($isbnClean);
                $ndlUrl   = 'https://ndlsearch.ndl.go.jp/search?cs=bib&display=panel&from=0&size=20&keyword=' . urlencode($isbnClean);
              ?>
              <div class="d-flex flex-wrap align-items-center gap-2 pt-2 border-top">
                <span class="text-muted small me-1">この本を調べる：</span>
                <a href="<?= h($calilUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-secondary">
                  <i class="fa-solid fa-building-columns me-1"></i>カーリル
                </a>
                <a href="<?= h($ndlUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-secondary">
                  <i class="fa-solid fa-magnifying-glass me-1"></i>NDLサーチ
                </a>
                <span class="text-muted small ms-auto">ISBN: <?= h((string)$post['isbn']) ?></span>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($recentPosts): ?>
    <section class="mt-4 pt-2">
      <div class="d-flex align-items-center justify-content-between mb-2 px-1">
        <h2 class="h6 fw-bold text-secondary mb-0">
          <i class="fa-solid fa-layer-group me-1"></i>最近読んだ本
        </h2>
        <span class="small text-muted">ほかの読了記録</span>
      </div>

      <div class="row row-cols-1 row-cols-sm-3 g-2">
        <?php foreach ($recentPosts as $item): ?>
          <?php
            $itemId = (string)$item['id'];
            $itemCover = resolveDisplayCover($item, $dummyPath);
          ?>
          <div class="col">
            <a href="post.php?id=<?= urlencode($itemId) ?>" class="text-decoration-none text-dark d-block h-100">
              <div class="card shelf-card h-100 p-2">
                <div class="d-flex align-items-center gap-2">
                  <img
                    src="<?= h($itemCover) ?>"
                    alt="<?= h((string)($item['title'] ?? '')) ?>"
                    class="rounded flex-shrink-0"
                    style="width: 42px; height: 60px; object-fit: cover; background: #eef2f6;"
                    onerror="this.onerror=null;this.src='<?= h($dummyPath) ?>';"
                  >
                  <div class="min-w-0">
                    <div class="small fw-bold text-truncate"><?= h((string)($item['title'] ?? '')) ?></div>
                    <?php if (!empty($item['author'])): ?>
                      <div class="text-muted text-truncate" style="font-size: 0.75rem;">
                        <?= h((string)$item['author']) ?>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </a>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

</main>

<footer class="bg-light text-center py-3 mt-auto border-top">
  <div class="container">
    <p class="mb-0 text-muted">&copy; 2026 読了シェアメーカーくん | <a href="https://github.com/s0323861/book-share" class="text-decoration-none text-muted" target="_blank" rel="noopener noreferrer"><i class="fa-brands fa-github"></i> GitHub</a></p>
  </div>
</footer>
</body>
</html>
