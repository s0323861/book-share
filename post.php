<?php
declare(strict_types=1);

$logFile = __DIR__ . '/data/posts.jsonl';
$id = (string)($_GET['id'] ?? '');
$post = null;

if ($id !== '' && file_exists($logFile)) {
    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (is_array($row) && ($row['id'] ?? '') === $id) {
            $post = $row;
            break;
        }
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
    .book-card {
      border: 0;
      border-radius: 1.25rem;
      overflow: hidden;
      box-shadow: 0 12px 32px rgba(15, 23, 42, 0.07);
    }
    .book-accent-bar {
      height: 6px;
      background: linear-gradient(90deg, #0284c7, #0ea5e9, #38bdf8);
    }
    .cover-frame {
      width: 100%;
      max-width: 168px;
      aspect-ratio: 3 / 4;
      border-radius: 0.75rem;
      overflow: hidden;
      background: #eef2f6;
      box-shadow: 0 6px 18px rgba(15, 23, 42, 0.10);
    }
    .cover-frame img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }
    .quote-box {
      background: #f8fafc;
      border-left: 4px solid #0284c7;
      border-radius: 0 0.75rem 0.75rem 0;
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
                読了記録
              </span>
              <span class="text-muted small"><?= h((string)$post['created_at']) ?></span>
              <?php if (!empty($post['isbn'])): ?>
                <span class="text-muted small">ISBN: <?= h((string)$post['isbn']) ?></span>
              <?php endif; ?>
            </div>

            <h1 class="h3 fw-bold mb-1"><?= h((string)$post['title']) ?></h1>
            <?php if (!empty($post['author'])): ?>
              <div class="text-secondary mb-3"><?= h((string)$post['author']) ?></div>
            <?php endif; ?>

            <div class="quote-box p-3 mb-0">
              <div class="small text-muted mb-1">投稿メッセージ</div>
              <p class="mb-0 fs-6 lh-base"><?= h((string)$post['post_text']) ?></p>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</main>

<footer class="bg-light text-center py-3 mt-auto border-top">
  <div class="container">
    <p class="mb-0 text-muted">&copy; 2026 読了シェアメーカーくん | <a href="https://github.com/s0323861" class="text-decoration-none text-muted" target="_blank" rel="noopener noreferrer"><i class="fa-brands fa-github"></i> GitHub</a></p>
  </div>
</footer>
</body>
</html>