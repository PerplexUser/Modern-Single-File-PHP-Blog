<?php
/**
 * Modern Single-File PHP Blog 📝✨
 * --------------------------------
 * Features:
 *  - MySQL (PDO) with utf8mb4 (emoji-safe)
 *  - Auto-creates tables (posts, comments)
 *  - Create posts with image upload 📷
 *  - List + view posts, add comments 💬
 *  - Stores commenter name, email, website
 *  - Basic CSRF protection + validation
 *  - Clean, modern UI with emojis
 *
 * Usage:
 *  1) Fill in the MySQL credentials below.
 *  2) Upload this file as blog.php (or any name) to your server.
 *  3) Ensure the /uploads directory is writable (this script will try to create it).
 *  4) Open the page, create your first post, and start blogging!
 *
 * Security tips:
 *  - Consider adding HTTP auth or a separate admin guard for creating posts if your site is public.
 *  - Keep PHP updated. Limit max upload size via php.ini.
 *  - Optionally add an .htaccess to disallow executing scripts inside /uploads.
 */

declare(strict_types=1);
session_start();

// -----------------------
// CONFIG — EDIT THIS AREA
// -----------------------
const DB_HOST    = 'localhost';
const DB_NAME    = 'your_database';   // ← change me
const DB_USER    = 'your_username';   // ← change me
const DB_PASS    = 'your_password';   // ← change me
const DB_CHARSET = 'utf8mb4';         // keep utf8mb4 for emoji support

// If your blog lives at a subpath, set BASE_PATH to that path (leading slash, no trailing slash), e.g. '/blog'.
const BASE_PATH  = ''; // '' for site root

// Maximum image upload size (in bytes). Also ensure php.ini limits (upload_max_filesize, post_max_size) are sufficient.
const MAX_UPLOAD_BYTES = 5 * 1024 * 1024; // 5 MB

// Allowed MIME types for uploads
const ALLOWED_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
];

// -----------------------
// DB CONNECT
// -----------------------
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;

    if (DB_NAME === 'your_database' || DB_USER === 'your_username' || DB_PASS === 'your_password') {
        http_response_code(500);
        exit('<h2>⚠️ Database not configured</h2><p>Please open this PHP file and set DB_NAME, DB_USER, DB_PASS.</p>');
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // Ensure tables exist
    $pdo->exec("CREATE TABLE IF NOT EXISTS posts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        content MEDIUMTEXT NOT NULL,
        image_path VARCHAR(255) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS comments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        post_id INT UNSIGNED NOT NULL,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(255) NOT NULL,
        website VARCHAR(255) DEFAULT NULL,
        comment TEXT NOT NULL,
        ip VARCHAR(45) DEFAULT NULL,
        user_agent VARCHAR(255) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX (post_id),
        CONSTRAINT fk_comments_post
            FOREIGN KEY (post_id) REFERENCES posts(id)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    return $pdo;
}

// -----------------------
// HELPERS
// -----------------------
function base_url(string $path = ''): string {
    $prefix = BASE_PATH;
    if ($prefix !== '' && $prefix[0] !== '/') $prefix = '/' . $prefix;
    return $prefix . '/' . ltrim($path, '/');
}

function e(?string $str): string {
    return htmlspecialchars($str ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function truncate(string $text, int $limit = 240): string {
    return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit) . '…' : $text;
}

function human_date(string $sqlDate): string {
    $dt = new DateTime($sqlDate);
    return $dt->format('F j, Y \a\t H:i');
}

function flash_set(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function flash_show(): void {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        echo '<div class="flash ' . e($f['type']) . '">' . e($f['message']) . '</div>';
        unset($_SESSION['flash']);
    }
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): void {
    echo '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_guard(): void {
    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'])) {
        http_response_code(400);
        exit('Invalid CSRF token.');
    }
}

function gravatar(string $email, int $size = 48): string {
    $hash = md5(strtolower(trim($email)));
    return "https://www.gravatar.com/avatar/$hash?s=$size&d=identicon";
}

function ensure_upload_dir(): string {
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        http_response_code(500);
        exit('<h2>📂 Uploads directory not writable</h2><p>Please create <code>uploads</code> and make it writable by the web server.</p>');
    }
    return $dir;
}

function handle_image_upload(?array $file): ?string {
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null; // no upload
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload failed with error code ' . (int)$file['error']);
    }

    if (($file['size'] ?? 0) > MAX_UPLOAD_BYTES) {
        throw new RuntimeException('File too large. Max is ' . (int)MAX_UPLOAD_BYTES . ' bytes.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    if (!isset(ALLOWED_MIMES[$mime])) {
        throw new RuntimeException('Unsupported file type.');
    }

    $ext = ALLOWED_MIMES[$mime];
    $dir = ensure_upload_dir();
    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = $dir . '/' . $name;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Failed to move uploaded file.');
    }

    // Return web path
    return 'uploads/' . $name;
}

// -----------------------
// ROUTER
// -----------------------
$action = $_GET['action'] ?? 'list';

// -----------------------
// HANDLERS
// -----------------------
function action_list(): void {
    $stmt = db()->query('SELECT id, title, content, image_path, created_at FROM posts ORDER BY created_at DESC');
    $posts = $stmt->fetchAll();
    render_header('📝 My Modern Blog');
    echo '<div class="topbar"><a class="button" href="' . e(base_url('?action=new')) . '">✍️ New Post</a></div>';
    flash_show();

    if (!$posts) {
        echo '<p class="empty">No posts yet. Be the first to write one! ✨</p>';
    }

    echo '<div class="posts">';
    foreach ($posts as $p) {
        echo '<article class="card">';
        if (!empty($p['image_path'])) {
            echo '<a href="' . e(base_url('?action=view&id=' . (int)$p['id'])) . '"><img class="cover" src="' . e($p['image_path']) . '" alt="Cover image"></a>';
        }
        echo '<h2><a href="' . e(base_url('?action=view&id=' . (int)$p['id'])) . '">' . e($p['title']) . '</a></h2>';
        echo '<p class="meta">' . e(human_date($p['created_at'])) . '</p>';
        echo '<p>' . nl2br(e(truncate($p['content']))) . '</p>';
        echo '<p><a class="readmore" href="' . e(base_url('?action=view&id=' . (int)$p['id'])) . '">Read more →</a></p>';
        echo '</article>';
    }
    echo '</div>';
    render_footer();
}

function action_new_form(): void {
    render_header('✍️ New Post');
    flash_show();
    echo '<form class="card form" action="' . e(base_url('?action=create')) . '" method="post" enctype="multipart/form-data">';
    csrf_field();
    echo '<label>Title <span>*</span><input type="text" name="title" required maxlength="255"></label>';
    echo '<label>Content <span>*</span><textarea name="content" rows="10" required placeholder="Write your story here... You can use emojis like 🎉🔥🍀"></textarea></label>';
    echo '<label>Featured Image <small>(JPG/PNG/GIF/WebP, up to ' . (int)(MAX_UPLOAD_BYTES/1024/1024) . 'MB)</small><input type="file" name="image" accept="image/*"></label>';
    echo '<div class="actions"><button type="submit" class="button">Publish 🚀</button> <a class="button ghost" href="' . e(base_url()) . '">Cancel</a></div>';
    echo '</form>';
    render_footer();
}

function action_create_post(): void {
    csrf_guard();
    $title   = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');

    if ($title === '' || $content === '') {
        flash_set('error', 'Please provide both title and content.');
        header('Location: ' . base_url('?action=new'));
        exit;
    }

    try {
        $imagePath = handle_image_upload($_FILES['image'] ?? null);
    } catch (Throwable $e) {
        flash_set('error', 'Image upload failed: ' . $e->getMessage());
        header('Location: ' . base_url('?action=new'));
        exit;
    }

    $stmt = db()->prepare('INSERT INTO posts (title, content, image_path) VALUES (?, ?, ?)');
    $stmt->execute([$title, $content, $imagePath]);
    $id = (int)db()->lastInsertId();

    flash_set('success', 'Post published!');
    header('Location: ' . base_url('?action=view&id=' . $id));
    exit;
}

function action_view_post(): void {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(404);
        exit('Post not found.');
    }

    $stmt = db()->prepare('SELECT * FROM posts WHERE id = ?');
    $stmt->execute([$id]);
    $post = $stmt->fetch();
    if (!$post) {
        http_response_code(404);
        exit('Post not found.');
    }

    $cstmt = db()->prepare('SELECT * FROM comments WHERE post_id = ? ORDER BY created_at ASC');
    $cstmt->execute([$id]);
    $comments = $cstmt->fetchAll();

    render_header(e($post['title']));
    flash_show();

    echo '<article class="card single">';
    if (!empty($post['image_path'])) {
        echo '<img class="cover" src="' . e($post['image_path']) . '" alt="Cover image">';
    }
    echo '<h1>' . e($post['title']) . '</h1>';
    echo '<p class="meta">Published ' . e(human_date($post['created_at'])) . '</p>';
    echo '<div class="content">' . nl2br(e($post['content'])) . '</div>';
    echo '</article>';

    // Comments
    echo '<section class="card comments">';
    echo '<h3>💬 ' . count($comments) . ' Comment' . (count($comments) === 1 ? '' : 's') . '</h3>';

    if ($comments) {
        echo '<ul class="comment-list">';
        foreach ($comments as $c) {
            $avatar = gravatar($c['email']);
            echo '<li class="comment">';
            echo '<img class="avatar" src="' . e($avatar) . '" alt="avatar">';
            echo '<div class="c-body">';
            echo '<div class="c-head">';
            $name = e($c['name']);
            if (!empty($c['website']) && filter_var($c['website'], FILTER_VALIDATE_URL)) {
                $safeUrl = e($c['website']);
                echo '<strong><a href="' . $safeUrl . '" rel="nofollow noopener" target="_blank">' . $name . '</a></strong>';
            } else {
                echo '<strong>' . $name . '</strong>';
            }
            echo '<span class="date">' . e(human_date($c['created_at'])) . '</span>';
            echo '</div>';
            echo '<p>' . nl2br(e($c['comment'])) . '</p>';
            echo '</div>';
            echo '</li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="empty">Be the first to comment! 🗨️</p>';
    }

    echo '<h4>Leave a comment</h4>';
    echo '<form class="form" action="' . e(base_url('?action=comment&id=' . (int)$post['id'])) . '" method="post">';
    csrf_field();
    echo '<label>Name <span>*</span><input type="text" name="name" required maxlength="100"></label>';
    echo '<label>Email <span>*</span><input type="email" name="email" required maxlength="255"></label>';
    echo '<label>Website <small>(optional)</small><input type="url" name="website" maxlength="255" placeholder="https://example.com"></label>';
    echo '<label>Comment <span>*</span><textarea name="comment" rows="5" required placeholder="Say something nice 🙂"></textarea></label>';
    echo '<div class="actions"><button class="button" type="submit">Post Comment ✉️</button></div>';
    echo '</form>';

    echo '</section>';

    echo '<p class="back"><a href="' . e(base_url()) . '">← Back to all posts</a></p>';

    render_footer();
}

function action_add_comment(): void {
    csrf_guard();
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(404);
        exit('Post not found.');
    }

    $name    = trim($_POST['name'] ?? '');
    $email   = trim($_POST['email'] ?? '');
    $website = trim($_POST['website'] ?? '');
    $comment = trim($_POST['comment'] ?? '');

    if ($name === '' || $email === '' || $comment === '') {
        flash_set('error', 'Name, email and comment are required.');
        header('Location: ' . base_url('?action=view&id=' . $id));
        exit;
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash_set('error', 'Please provide a valid email address.');
        header('Location: ' . base_url('?action=view&id=' . $id));
        exit;
    }

    if ($website !== '' && !filter_var($website, FILTER_VALIDATE_URL)) {
        flash_set('error', 'Website URL is invalid.');
        header('Location: ' . base_url('?action=view&id=' . $id));
        exit;
    }

    // Ensure the post exists
    $exists = db()->prepare('SELECT COUNT(*) FROM posts WHERE id = ?');
    $exists->execute([$id]);
    if ((int)$exists->fetchColumn() === 0) {
        http_response_code(404);
        exit('Post not found.');
    }

    $stmt = db()->prepare('INSERT INTO comments (post_id, name, email, website, comment, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $id,
        $name,
        $email,
        $website !== '' ? $website : null,
        $comment,
        $_SERVER['REMOTE_ADDR'] ?? null,
        substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250),
    ]);

    flash_set('success', 'Thanks for your comment!');
    header('Location: ' . base_url('?action=view&id=' . $id) . '#comments');
    exit;
}

// -----------------------
// RENDERING
// -----------------------
function render_header(string $title = 'My Blog'): void {
    $fullTitle = $title . ' · Blog';
    echo '<!DOCTYPE html><html lang="en"><head>';
    echo '<meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . e($fullTitle) . '</title>';
    echo '<meta name="color-scheme" content="light dark">';
    echo '<style>' . css() . '</style>';
    echo '</head><body>';
    echo '<header class="site-header">';
    echo '<div class="container">';
    echo '<a class="brand" href="' . e(base_url()) . '">✨ Modern PHP Blog</a>';
    echo '<nav class="nav"><a href="' . e(base_url()) . '">Home</a><a href="' . e(base_url('?action=new')) . '">Write</a></nav>';
    echo '</div>';
    echo '</header>';
    echo '<main class="container">';
}

function render_footer(): void {
    echo '</main>';
    echo '<footer class="site-footer">';
    echo '<div class="container">';
    echo '<p>www.perplex.click</p>';
    echo '</div>';
    echo '</footer>';
    echo '</body></html>';
}

function css(): string {
    return <<<CSS
:root{--bg: #0b0c0f;--fg:#eaeef2;--muted:#9aa4b2;--card:#12151a;--accent:#6759ff;--accent-2:#00d5ff;--ok:#27c59a;--err:#ff6b6b;--shadow:0 10px 30px rgba(0,0,0,.25)}
@media (prefers-color-scheme: light){:root{--bg:#f7f9fc;--fg:#10121a;--muted:#5a6573;--card:#fff;--shadow:0 10px 30px rgba(0,0,0,.08)}}
*{box-sizing:border-box}html,body{margin:0;padding:0;background:var(--bg);color:var(--fg);font:16px/1.6 system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Cantarell,Helvetica,Arial,sans-serif}
a{color:var(--accent);text-decoration:none}a:hover{text-decoration:underline}
.container{max-width:980px;margin:0 auto;padding:24px}
.site-header{position:sticky;top:0;background:rgba(0,0,0,.2);backdrop-filter:saturate(180%) blur(10px);border-bottom:1px solid rgba(255,255,255,.06);z-index:10}
.site-header .brand{font-weight:700;font-size:20px}
.nav a{margin-left:16px;opacity:.9}
.site-footer{border-top:1px solid rgba(255,255,255,.08);margin-top:48px}
.topbar{display:flex;justify-content:flex-end;margin:8px 0 16px}
.button{display:inline-block;background:linear-gradient(135deg,var(--accent),var(--accent-2));color:white;border:none;padding:10px 14px;border-radius:14px;box-shadow:var(--shadow);font-weight:600}
.button.ghost{background:transparent;color:var(--fg);border:1px solid rgba(255,255,255,.2);box-shadow:none}
.card{background:var(--card);border-radius:16px;box-shadow:var(--shadow);padding:18px;margin:16px 0;border:1px solid rgba(255,255,255,.06)}
.card.single .cover{width:100%;height:auto;border-radius:12px;margin-bottom:12px}
.posts{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px}
.card .cover{width:100%;height:180px;object-fit:cover;border-radius:12px;display:block;margin-bottom:8px}
.meta{color:var(--muted);font-size:14px;margin-top:-6px}
.readmore{font-weight:600}
.empty{color:var(--muted)}
.form label{display:block;margin:10px 0}
.form input[type="text"],.form input[type="email"],.form input[type="url"],.form textarea,.form input[type="file"]{width:100%;padding:10px;border-radius:12px;border:1px solid rgba(255,255,255,.15);background:transparent;color:inherit}
.form .actions{margin-top:12px}
.flash{padding:10px 12px;border-radius:12px;margin:12px 0;font-weight:600}
.flash.success{background:rgba(39,197,154,.12);border:1px solid rgba(39,197,154,.35)}
.flash.error{background:rgba(255,107,107,.12);border:1px solid rgba(255,107,107,.35)}
.comments h3{margin-top:0}
.comment-list{list-style:none;padding:0;margin:0}
.comment{display:flex;gap:12px;padding:12px 0;border-bottom:1px dashed rgba(255,255,255,.08)}
.comment:last-child{border-bottom:none}
.avatar{width:48px;height:48px;border-radius:50%}
.c-body{flex:1}
.c-head{display:flex;justify-content:space-between;align-items:center}
.c-head .date{color:var(--muted);font-size:13px}
.back{margin:24px 0}
CSS;
}

// -----------------------
// DISPATCH
// -----------------------
try {
    switch ($action) {
        case 'new':
            action_new_form();
            break;
        case 'create':
            action_create_post();
            break;
        case 'view':
            action_view_post();
            break;
        case 'comment':
            action_add_comment();
            break;
        case 'list':
        default:
            action_list();
    }
} catch (Throwable $e) {
    http_response_code(500);
    render_header('Error');
    echo '<div class="card"><h2>😵 Oops! An error occurred.</h2><pre style="white-space:pre-wrap">' . e($e->getMessage()) . '</pre></div>';
    render_footer();
}

// -----------------------
// Optional .htaccess suggestion (place in /uploads):
//
// <IfModule mod_php7.c>
//   php_flag engine off
// </IfModule>
// <FilesMatch "\\.(php|phar|phtml)$">
//   Deny from all
// </FilesMatch>
//
// -----------------------
?>
