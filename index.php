<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Tokyo');

$dataDir = __DIR__ . '/data';
$coverDir = $dataDir . '/covers';
$logFile = $dataDir . '/posts.jsonl';

if (!is_dir($coverDir)) {
    mkdir($coverDir, 0755, true);
}
if (!file_exists($logFile)) {
    touch($logFile);
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalizeIsbn(string $raw): string
{
    return strtoupper(preg_replace('/[^0-9Xx]/', '', $raw) ?? '');
}

function httpGetJson(string $url): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => 'BookSharePHP/1.0',
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // curl_close($ch);

    if ($body === false || $status < 200 || $status >= 300) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function fetchBookByIsbn(string $isbn): array
{
    $title = '';
    $author = '';
    $coverUrl = '';

    // 1. openBD（和書優先）
    $obd = httpGetJson('https://api.openbd.jp/v1/get?isbn=' . urlencode($isbn));
    if (!empty($obd[0]['summary']) && is_array($obd[0]['summary'])) {
        $s = $obd[0]['summary'];
        $title = trim((string)($s['title'] ?? ''));
        $author = trim((string)($s['author'] ?? ''));
        $coverUrl = trim((string)($s['cover'] ?? ''));
    }

    // 2. フォールバック：Google Books
    if ($title === '') {
        $gb = httpGetJson('https://www.googleapis.com/books/v1/volumes?q=isbn:' . urlencode($isbn));
        $info = $gb['items'][0]['volumeInfo'] ?? null;
        if (is_array($info)) {
            $title = trim((string)($info['title'] ?? ''));
            $authors = $info['authors'] ?? [];
            $author = is_array($authors) ? implode(', ', $authors) : '';
            $thumb = (string)($info['imageLinks']['thumbnail'] ?? '');
            $coverUrl = preg_replace('/^http:/i', 'https:', $thumb) ?? '';
        }
    }

    return [
        'title' => $title,
        'author' => $author,
        'cover_url' => $coverUrl,
    ];
}

function cacheCoverImage(string $coverUrl, string $id, string $coverDir): string
{
    if ($coverUrl === '' || !preg_match('#^https?://#i', $coverUrl)) {
        return '';
    }
    $ch = curl_init($coverUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => 'BookSharePHP/1.0',
    ]);
    $bytes = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $mime = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    // curl_close($ch);

    if ($bytes === false || $status < 200 || $status >= 300 || strlen($bytes) < 200) {
        return '';
    }

    $ext = 'jpg';
    if (str_contains($mime, 'png')) {
        $ext = 'png';
    } elseif (str_contains($mime, 'webp')) {
        $ext = 'webp';
    }

    $filename = $id . '.' . $ext;
    $dest = $coverDir . '/' . $filename;
    file_put_contents($dest, $bytes);
    return 'data/covers/' . $filename;
}

function loadPosts(string $logFile): array
{
    $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $posts = [];
    foreach ($lines as $line) {
        $item = json_decode($line, true);
        if (is_array($item) && !empty($item['id'])) {
            $posts[] = $item;
        }
    }
    return array_reverse(loadPostsChronological($logFile));
}

function savePosts(string $logFile, array $postsChronological): bool
{
    $tmpFile = $logFile . '.tmp';
    $lines = [];
    foreach ($postsChronological as $post) {
        if (is_array($post) && !empty($post['id'])) {
            $lines[] = json_encode($post, JSON_UNESCAPED_UNICODE);
        }
    }
    $content = $lines ? implode(PHP_EOL, $lines) . PHP_EOL : '';

    $fp = fopen($logFile, 'c+b');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    ftruncate($fp, 0);
    rewind($fp);
    $written = fwrite($fp, $content);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    return $written !== false;
}

function loadPostsChronological(string $logFile): array
{
    $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $posts = [];
    foreach ($lines as $line) {
        $item = json_decode($line, true);
        if (is_array($item) && !empty($item['id'])) {
            $posts[] = $item;
        }
    }
    return $posts;
}

$error = '';
$notice = '';
$draft = [
    'isbn' => '',
    'title' => '',
    'author' => '',
    'cover_url' => '',
    'comment' => '',
];
$savedPost = null;

if ($notice === '' && isset($_GET['msg'])) {
    if ($_GET['msg'] === 'updated') {
        $notice = '投稿内容を更新しました。';
    } elseif ($_GET['msg'] === 'deleted') {
        $notice = '投稿を削除しました。';
    }
}

$action = $_POST['action'] ?? '';

if (isset($_GET['clear'])) {
    header('Location: ./');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($action === 'lookup') {
        $isbn = normalizeIsbn((string)($_POST['isbn'] ?? ''));
        $draft['isbn'] = $isbn;
        $draft['comment'] = trim((string)($_POST['comment'] ?? ''));

        if (!preg_match('/^(\d{10}|\d{9}X|\d{13})$/', $isbn)) {
            $error = 'ISBNは10桁または13桁で入力してください。';
        } else {
            $book = fetchBookByIsbn($isbn);
            if ($book['title'] === '') {
                $error = '書誌情報を取得できませんでした。タイトルを手入力して保存することもできます。';
            }
            $draft['title'] = $book['title'];
            $draft['author'] = $book['author'];
            $draft['cover_url'] = $book['cover_url'];
        }
    } elseif ($action === 'save') {
        $isbn = normalizeIsbn((string)($_POST['isbn'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $author = trim((string)($_POST['author'] ?? ''));
        $coverUrl = trim((string)($_POST['cover_url'] ?? ''));
        $comment = trim((string)($_POST['comment'] ?? ''));

        $draft = compact('isbn', 'title', 'author', 'cover_url', 'comment');

        if ($title === '') {
            $error = 'タイトルは必須です。';
        } else {
            $id = bin2hex(random_bytes(6));
            $localCover = cacheCoverImage($coverUrl, $id, $coverDir);
            $postText = sprintf('「%s」（%s）読み終わりました！', $title, $author);
            if ($comment !== '') {
                $postText .= ' ' . $comment;
            }

            $record = [
                'id' => $id,
                'isbn' => $isbn,
                'title' => $title,
                'author' => $author,
                'cover_url' => $coverUrl,
                'local_cover' => $localCover,
                'comment' => $comment,
                'post_text' => $postText,
                'created_at' => date('Y-m-d H:i'),
            ];

            $fp = fopen($logFile, 'ab');
            if ($fp && flock($fp, LOCK_EX)) {
                fwrite($fp, json_encode($record, JSON_UNESCAPED_UNICODE) . PHP_EOL);
                fflush($fp);
                flock($fp, LOCK_UN);
                fclose($fp);

                $savedPost = $record;
                $notice = '投稿内容を保存しました。下のボタンからXに共有できます。';
            } else {
                $error = '保存ファイルに書き込めませんでした。data/ の権限を確認してください。';
            }
        }
    } elseif ($action === 'update') {
        $targetId = (string)($_POST['id'] ?? '');
        $title = trim((string)($_POST['title'] ?? ''));
        $author = trim((string)($_POST['author'] ?? ''));
        $comment = trim((string)($_POST['comment'] ?? ''));

        if ($targetId === '' || $title === '') {
            $error = 'タイトルは必須です。';
        } else {
            $chronological = loadPostsChronological($logFile);
            $found = false;
            foreach ($chronological as &$row) {
                if ($row['id'] === $targetId) {
                    $row['title'] = $title;
                    $row['author'] = $author;
                    $row['comment'] = $comment;
                    $postText = sprintf('「%s」%s の本を読み終わりました。', $title, $author);
                    if ($comment !== '') {
                        $postText .= ' ' . $comment;
                    }
                    $row['post_text'] = $postText;
                    $found = true;
                    break;
                }
            }
            unset($row);

            if ($found && savePosts($logFile, $chronological)) {
                header('Location: ?id=' . urlencode($targetId) . '&msg=updated');
                exit;
            }
            $error = '投稿の更新に失敗しました。';
        }
    } elseif ($action === 'delete') {
        $targetId = (string)($_POST['id'] ?? '');
        if ($targetId !== '') {
            $chronological = loadPostsChronological($logFile);
            $next = [];
            $deletedCover = '';
            foreach ($chronological as $row) {
                if ($row['id'] === $targetId) {
                    $deletedCover = (string)($row['local_cover'] ?? '');
                    continue;
                }
                $next[] = $row;
            }

            if (savePosts($logFile, $next)) {
                if ($deletedCover !== '' && preg_match('#^data/covers/[a-zA-Z0-9._-]+$#', $deletedCover)) {
                    $fullCover = __DIR__ . '/' . $deletedCover;
                    if (is_file($fullCover)) {
                        @unlink($fullCover);
                    }
                }
                header('Location: ./?msg=deleted');
                exit;
            }
            $error = '投稿の削除に失敗しました。';
        }
    }
}

$posts = loadPosts($logFile);
$selectedId = (string)($_GET['id'] ?? ($savedPost['id'] ?? ($posts[0]['id'] ?? '')));
$selectedPost = null;
foreach ($posts as $p) {
    if ($p['id'] === $selectedId) {
        $selectedPost = $p;
        break;
    }
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
$baseUrl = $scheme . '://' . $host . ($baseDir === '' ? '' : $baseDir);

$dummyPath = 'dummy.png'; // assets/dummy.png に置くなら 'assets/dummy.png'
$dummyUrl  = $baseUrl . '/' . $dummyPath;

function resolveCoverSrc(array $post, string $fallback): string
{
    if (!empty($post['local_cover']) && is_file(__DIR__ . '/' . $post['local_cover'])) {
        return $post['local_cover'];
    }
    if (!empty($post['cover_url'])) {
        return $post['cover_url'];
    }
    return $fallback;
}

?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>読了シェアメーカーくん</title>
  <link rel="icon" href="favicon.ico" sizes="256x256">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <script src="https://kit.fontawesome.com/0284d9f4ee.js" crossorigin="anonymous"></script>
</head>
<body class="bg-light d-flex flex-column min-vh-100">
<nav class="navbar navbar-expand-lg bg-white border-bottom mb-4">
  <div class="container-fluid">
    <span class="navbar-brand mb-0 h1"><i class="fa-solid fa-share-nodes"></i> 読了シェアメーカーくん</span>
  </div>
</nav>

<div class="container-fluid px-4 pb-5">
  <div class="row g-4">
    <!-- 左カラム：過去投稿一覧 -->
    <div class="col-12 col-lg-5">
      <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold">
          過去の投稿一覧（<?= count($posts) ?>件）
        </div>
        <div class="list-group list-group-flush" style="max-height: 75vh; overflow-y: auto;">
          <?php if (!$posts): ?>
            <div class="list-group-item text-muted small">まだ投稿履歴はありません。</div>
          <?php else: ?>
            <?php foreach ($posts as $p): ?>
              <?php
                $isActive = ($selectedPost && $selectedPost['id'] === $p['id']);
                $thumb = resolveCoverSrc($p, $dummyPath);
                $shareUrl = $baseUrl . '/post.php?id=' . urlencode($p['id']);
                $intentUrl = 'https://x.com/intent/tweet?text=' . rawurlencode($p['post_text']) . '&url=' . rawurlencode($shareUrl);
              ?>
              <div class="list-group-item <?= $isActive ? 'active' : '' ?>">
                <div class="d-flex gap-3">
                  <?php if ($thumb !== ''): ?>
                    <img src="<?= h($thumb) ?>" alt="<?= h($p['title']) ?>" style="width:48px;height:68px;object-fit:cover;" class="rounded flex-shrink-0" onerror="this.onerror=null;this.src='<?= h($dummyPath) ?>';">
                  <?php endif; ?>
                  <div class="flex-grow-1 min-w-0">
                    <div class="small opacity-75"><?= h($p['created_at']) ?></div>
                    <div class="fw-bold text-truncate"><?= h($p['title']) ?></div>
                    <div class="small text-truncate"><?= h($p['author']) ?></div>
                    <div class="mt-2 d-flex flex-wrap gap-2">
                      <a href="?id=<?= urlencode($p['id']) ?>" class="btn btn-sm <?= $isActive ? 'btn-light' : 'btn-outline-secondary' ?>"><i class="fa-regular fa-hand-point-right"></i> 選択</a>
                      <a href="<?= h($shareUrl) ?>" target="_blank" rel="noopener" class="btn btn-sm <?= $isActive ? 'btn-light' : 'btn-outline-primary' ?>"><i class="fa-solid fa-arrow-up-right-from-square"></i> OGPページ</a>
                      <a href="<?= h($intentUrl) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-dark"><i class="fa-brands fa-x-twitter"></i> 投稿</a>
                      <button
                        type="button"
                        class="btn btn-sm <?= $isActive ? 'btn-light' : 'btn-outline-warning' ?> edit-post-btn"
                        data-bs-toggle="modal"
                        data-bs-target="#editPostModal"
                        data-id="<?= h($p['id']) ?>"
                        data-title="<?= h($p['title']) ?>"
                        data-author="<?= h($p['author']) ?>"
                        data-comment="<?= h($p['comment'] ?? '') ?>"
                      ><i class="fa-regular fa-pen-to-square"></i> 編集</button>
                      <form method="post" class="d-inline" onsubmit="return confirm('この投稿を削除しますか？');">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= h($p['id']) ?>">
                        <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-light' : 'btn-outline-danger' ?>"><i class="fa-solid fa-trash-can"></i> 削除</button>
                      </form>
                    </div>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- 右カラム：ISBN取得・編集・保存・X投稿 -->
    <div class="col-12 col-lg-7">
      <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= h($error) ?></div>
      <?php endif; ?>
      <?php if ($notice !== ''): ?>
        <div class="alert alert-success"><?= h($notice) ?></div>
      <?php endif; ?>

      <div class="card shadow-sm mb-4">
        <div class="card-header bg-white fw-bold">ISBNから書誌情報を取得</div>
        <div class="card-body">
          <form method="post" class="row g-2">
            <input type="hidden" name="action" value="lookup">
            <div class="col-sm-9">
              <input type="text" name="isbn" class="form-control" placeholder="例: 978-4-04-791474-2" value="<?= h($draft['isbn']) ?>" required>
            </div>
            <div class="col-sm-3 d-flex gap-2">
              <button type="submit" class="btn btn-primary flex-grow-1"><i class="fa-solid fa-circle-arrow-down"></i> 取得</button>
              <button type="button" id="clear-draft-btn" class="btn btn-outline-secondary"><i class="fa-solid fa-trash-can"></i> クリア</button>
            </div>
            <div class="col-12">
              <input type="text" name="comment" id="lookup-comment" class="form-control form-control-sm" placeholder="ひと言感想（任意）" value="<?= h($draft['comment']) ?>">
              <div class="d-flex flex-wrap gap-1 mt-2" id="quick-comments">
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-text="面白かったです！">面白かったです！</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-text="とても勉強になりました。">とても勉強になりました。</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-text="一気に読み終えました。">一気に読み終えました。</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-text="続きが気になります！">続きが気になります！</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-text="おすすめです。">おすすめです。</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-text="考えさせられる内容でした。">考えさせられる内容でした。</button>
              </div>
            </div>
          </form>
        </div>
      </div>

      <div class="card shadow-sm mb-4">
        <div class="card-header bg-white fw-bold">内容確認・テキスト保存</div>
        <div class="card-body">
          <form method="post" class="row g-3">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="isbn" value="<?= h($draft['isbn']) ?>">
            <input type="hidden" name="cover_url" value="<?= h($draft['cover_url']) ?>">

            <div class="col-md-3 text-center">
              <?php $draftCover = resolveCoverSrc($draft, $dummyPath); ?>
              <img src="<?= h($draftCover) ?>" alt="表紙" class="img-fluid rounded border" style="max-height:200px;">
            </div>

            <div class="col-md-9">
              <div class="mb-2">
                <label class="form-label small">タイトル</label>
                <input type="text" name="title" class="form-control" value="<?= h($draft['title']) ?>" required>
              </div>
              <div class="mb-2">
                <label class="form-label small">著者名</label>
                <input type="text" name="author" class="form-control" value="<?= h($draft['author']) ?>">
              </div>
              <div class="mb-2">
                <label class="form-label small">ひと言感想（任意）</label>
                <input type="text" name="comment" class="form-control" value="<?= h($draft['comment']) ?>">
              </div>
            </div>
            <div class="col-12 d-flex justify-content-end gap-2">
              <a href="index.php?clear=1" class="btn btn-outline-secondary"><i class="fa-solid fa-trash-can"></i> 入力をクリア</a>
              <button type="submit" class="btn btn-success"><i class="fa-regular fa-floppy-disk"></i> 保存してOGPリンクを作成</button>
            </div>
          </form>
        </div>
      </div>

      <?php if ($selectedPost): ?>
        <?php
          $shareUrl = $baseUrl . '/post.php?id=' . urlencode($selectedPost['id']);
          $intentUrl = 'https://x.com/intent/tweet?text=' . rawurlencode($selectedPost['post_text']) . '&url=' . rawurlencode($shareUrl);
          $previewCover = $selectedPost['local_cover'] !== '' ? $selectedPost['local_cover'] : $selectedPost['cover_url'];
        ?>
        <div class="card shadow-sm">
          <div class="card-header bg-white fw-bold">選択中の投稿プレビュー（Xカード用URL）</div>
          <div class="card-body">
            <p class="mb-2"><?= h($selectedPost['post_text']) ?></p>
            <div class="input-group mb-3">
              <span class="input-group-text">共有URL</span>
              <input type="text" class="form-control" readonly value="<?= h($shareUrl) ?>">
            </div>
            <div class="border rounded p-3 bg-light d-flex gap-3 align-items-center mb-3">
              <?php $selectedCover = resolveCoverSrc($selectedPost, $dummyPath); ?>
              <img src="<?= h($selectedCover) ?>" alt="<?= h($selectedPost['title']) ?>" class="rounded border" style="width:64px;height:90px;object-fit:cover;" onerror="this.onerror=null;this.src='<?= h($dummyPath) ?>';">
              <div>
                <div class="fw-bold"><?= h($selectedPost['title']) ?></div>
                <div class="small text-muted"><?= h($selectedPost['author']) ?></div>
                <div class="small text-muted mt-1"><?= h($host) ?></div>
              </div>
            </div>
            <a href="<?= h($intentUrl) ?>" target="_blank" rel="noopener" class="btn btn-dark"><i class="fa-brands fa-x-twitter"></i> 投稿する</a>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<footer class="bg-light text-center py-3 mt-auto border-top">
  <div class="container">
  <p class="mb-0 text-muted">&copy; 2026 読了シェアメーカーくん | <a href="https://github.com/s0323861" class="text-decoration-none text-muted" target="_blank" rel="noopener noreferrer"><i class="fa-brands fa-github"></i> GitHub</a></p>
  </div>
</footer>

<script>
document.getElementById('clear-draft-btn')?.addEventListener('click', () => {
  const lookupForm = document.querySelector('form input[name="action"][value="lookup"]')?.closest('form');
  const saveForm = document.querySelector('form input[name="action"][value="save"]')?.closest('form');

  if (lookupForm) {
    lookupForm.querySelectorAll('input[type="text"]').forEach((el) => { el.value = ''; });
  }
  if (saveForm) {
    saveForm.querySelectorAll('input[type="text"], input[name="isbn"], input[name="cover_url"]').forEach((el) => {
      el.value = '';
    });
    const img = saveForm.querySelector('img');
    if (img) {
      img.src = <?= json_encode($dummyPath, JSON_UNESCAPED_SLASHES) ?>;
    }
  }
});

document.querySelectorAll('#quick-comments button[data-text]').forEach((btn) => {
  btn.addEventListener('click', () => {
    const text = btn.dataset.text || '';
    const lookupComment = document.getElementById('lookup-comment');
    const saveComment = document.querySelector('form input[name="action"][value="save"]')
      ?.closest('form')
      ?.querySelector('input[name="comment"]');

    /* 上書きするパターン（追記したい場合は下記のコメントアウトを使用）
    if (lookupComment) {
      lookupComment.value = text;
    }
    if (saveComment) {
      saveComment.value = text;
    }
    */
    // 追記したい場合はこちらに差し替え：
    [lookupComment, saveComment].forEach((el) => {
      if (!el) return;
      el.value = el.value.trim() === '' ? text : `${el.value.trim()} ${text}`;
    });
  });
});
</script>

<div class="modal fade" id="editPostModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">投稿内容を編集</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="閉じる"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="id" id="edit-post-id">
        <div class="mb-3">
          <label class="form-label small">タイトル</label>
          <input type="text" name="title" id="edit-post-title" class="form-control" required>
        </div>
        <div class="mb-3">
          <label class="form-label small">著者名</label>
          <input type="text" name="author" id="edit-post-author" class="form-control">
        </div>
        <div class="mb-0">
          <label class="form-label small">ひと言感想（任意）</label>
          <input type="text" name="comment" id="edit-post-comment" class="form-control">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">キャンセル</button>
        <button type="submit" class="btn btn-primary">更新して保存</button>
      </div>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.querySelectorAll('.edit-post-btn').forEach((btn) => {
  btn.addEventListener('click', () => {
    document.getElementById('edit-post-id').value = btn.dataset.id || '';
    document.getElementById('edit-post-title').value = btn.dataset.title || '';
    document.getElementById('edit-post-author').value = btn.dataset.author || '';
    document.getElementById('edit-post-comment').value = btn.dataset.comment || '';
  });
});
</script>
</body>
</html>