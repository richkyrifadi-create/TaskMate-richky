<?php
require 'config/database.php';
require 'config/auth.php';
require_login();
require 'config/semester.php';
require 'config/admin.php';

$q=$pdo->prepare('SELECT name,semester,academic_year FROM users WHERE id=?');
$q->execute([$_SESSION['user_id']]);
$u=$q->fetch();
if(!$u) { session_destroy(); header('Location:login.php'); exit; }

$isAdmin=is_admin($pdo,(int)$_SESSION['user_id']);
$allowed=['dashboard','tasks','deadlines'];
if($isAdmin) $allowed[]='admin'; // halaman admin hanya terbuka untuk akun ber-role admin
$page=$_GET['page']??'dashboard';
if(!in_array($page,$allowed,true)) $page='dashboard';
$initial=mb_strtoupper(mb_substr($u['name'],0,1));
$titles=['dashboard'=>'Dashboard','tasks'=>'Semua Tugas','deadlines'=>'Deadline','admin'=>'Admin'];
$descriptions=['dashboard'=>'Ringkasan aktivitas akademik dan produktivitasmu.','tasks'=>'Kelola seluruh tugas kuliahmu di satu tempat.','deadlines'=>'Pantau tenggat tugas dari yang paling dekat.','admin'=>'Kelola akun pengguna TaskMate.'];

if($page==='admin') {
    // ---------- Hapus akun (POST + token CSRF), lalu redirect supaya refresh tidak mengirim ulang ----------
    if($_SERVER['REQUEST_METHOD']==='POST') {
        if(!csrf_valid($_POST['csrf']??null)) $_SESSION['flash']=['error','Sesi kedaluwarsa, silakan coba lagi.'];
        else $_SESSION['flash']=admin_delete_user($pdo,(int)$_SESSION['user_id'],(int)($_POST['user_id']??0));
        header('Location: index.php?page=admin'); exit;
    }
    $flash=$_SESSION['flash']??null; unset($_SESSION['flash']);
    // Daftar user + jumlah tugas (total & selesai) dalam satu query.
    $users=$pdo->query("SELECT u.id, u.name, u.email, u.role, u.semester, DATE_FORMAT(u.created_at,'%d-%m-%Y') joined,
        COUNT(t.id) total, COALESCE(SUM(t.completed),0) done
        FROM users u LEFT JOIN tasks t ON t.user_id = u.id
        GROUP BY u.id, u.name, u.email, u.role, u.semester, u.created_at
        ORDER BY u.role = 'admin' DESC, u.name ASC")->fetchAll();
    $totalUsers=count($users);
    $totalTasks=array_sum(array_column($users,'total'));
    $totalAdmins=count(array_filter($users,fn($r)=>$r['role']==='admin'));
}

if($page==='tasks') {
    // ---------- Sorting + paging (gaya Larry Ullman) ----------
    $perPage = 10;

    // Whitelist kolom: nilai dari URL hanya dipakai sebagai kunci, yang masuk ke SQL selalu dari array ini.
    $sortColumns = [
        'judul'    => 'title',
        'kategori' => 'category',
        'deadline' => 'deadline',
        'status'   => 'completed',
    ];
    $sort = $_GET['sort'] ?? 'deadline';
    if (!is_string($sort) || !isset($sortColumns[$sort])) $sort = 'deadline';
    $dir = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

    // Filter status juga lewat whitelist.
    $filters = ['all' => '', 'pending' => ' AND completed = 0', 'completed' => ' AND completed = 1'];
    $filter = $_GET['filter'] ?? 'all';
    if (!is_string($filter) || !isset($filters[$filter])) $filter = 'all';
    // Hanya tugas semester aktif (kosong kalau kolom semester belum ada di database).
    [$semWhere, $semParams] = semester_where($pdo, (int)$_SESSION['user_id']);
    $where = 'user_id = ?' . $filters[$filter] . $semWhere;
    $whereParams = array_merge([$_SESSION['user_id']], $semParams);

    // Hitung total baris dulu untuk menentukan jumlah halaman.
    $count = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE $where");
    $count->execute($whereParams);
    $totalRows = (int)$count->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));

    // Nomor halaman dijepit ke rentang 1..$totalPages.
    $currentPage = filter_var($_GET['hal'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
    $currentPage = min(max(1, $currentPage), $totalPages);
    $start = ($currentPage - 1) * $perPage;

    // Kolom kedua (deadline/id) bikin urutan stabil, jadi baris tidak lompat antarhalaman.
    $orderBy = $sortColumns[$sort] . ' ' . strtoupper($dir);
    if ($sort !== 'deadline') $orderBy .= ', deadline ASC';
    $orderBy .= ', id ' . strtoupper($dir);

    $q = $pdo->prepare("SELECT id, title, category, DATE_FORMAT(deadline, '%Y-%m-%d') deadline, completed
        FROM tasks WHERE $where ORDER BY $orderBy LIMIT $start, $perPage");
    $q->execute($whereParams);
    $taskRows = $q->fetchAll();
    $firstRow = $totalRows ? $start + 1 : 0;
    $lastRow = $start + count($taskRows);

    // Bikin URL halaman ini dengan parameter yang diganti seperlunya.
    function tasks_url(array $change = []): string {
        global $sort, $dir, $filter, $currentPage;
        $params = array_merge(['page' => 'tasks', 'sort' => $sort, 'dir' => $dir, 'filter' => $filter, 'hal' => $currentPage], $change);
        return 'index.php?' . http_build_query($params);
    }
    // Link judul kolom: klik kolom yang sama membalik arah, kolom lain mulai dari asc di halaman 1.
    function sort_link(string $key, string $label): string {
        global $sort, $dir;
        $active = $sort === $key;
        $nextDir = $active && $dir === 'asc' ? 'desc' : 'asc';
        $arrow = $active ? ($dir === 'asc' ? '▲' : '▼') : '↕';
        $aria = $active ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none';
        return '<th scope="col" aria-sort="' . $aria . '"><a class="sort-link' . ($active ? ' active' : '') . '" href="'
            . htmlspecialchars(tasks_url(['sort' => $key, 'dir' => $nextDir, 'hal' => 1])) . '">'
            . htmlspecialchars($label) . ' <span class="sort-arrow" aria-hidden="true">' . $arrow . '</span></a></th>';
    }
    function tanggal_indo(string $ymd): string {
        $hari = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
        $bulan = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        $t = DateTime::createFromFormat('!Y-m-d', $ymd);
        return $hari[(int)$t->format('w')] . ', ' . (int)$t->format('j') . ' ' . $bulan[(int)$t->format('n')] . ' ' . $t->format('Y');
    }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=htmlspecialchars($titles[$page])?> - TaskMate</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;0,600;1,500&family=Inter:wght@400;500;600&display=swap"><link rel="stylesheet" href="style.css?v=<?=filemtime(__DIR__.'/style.css')?>">
<script src="https://cdn.jsdelivr.net/npm/iconify-icon@2.1.0/dist/iconify-icon.min.js"></script>
<script src="script.js?v=<?=filemtime(__DIR__.'/script.js')?>" defer></script><script src="ui.js?v=<?=filemtime(__DIR__.'/ui.js')?>" defer></script>
</head>
<body data-view="<?=htmlspecialchars($page)?>">
<div class="app">
<aside class="sidebar"><div class="sidebar-inner">
  <a href="index.php?page=dashboard" class="brand" aria-label="TaskMate"><span class="brand-icon">T.</span> TaskMate</a>
  <p class="menu-label">Menu utama</p>
  <a href="index.php?page=dashboard" class="nav-link <?=$page==='dashboard'?'active':''?>"><iconify-icon icon="solar:widget-5-linear" aria-hidden="true"></iconify-icon><span>Dashboard</span></a>
  <a href="index.php?page=tasks" class="nav-link <?=$page==='tasks'?'active':''?>"><iconify-icon icon="solar:checklist-minimalistic-linear" aria-hidden="true"></iconify-icon><span>Semua Tugas</span></a>
  <a href="index.php?page=deadlines" class="nav-link <?=$page==='deadlines'?'active':''?>"><iconify-icon icon="solar:calendar-mark-linear" aria-hidden="true"></iconify-icon><span>Deadline</span></a>
  <?php if($isAdmin): ?><a href="index.php?page=admin" class="nav-link <?=$page==='admin'?'active':''?>"><iconify-icon icon="solar:shield-user-linear" aria-hidden="true"></iconify-icon><span>Admin</span></a><?php endif; ?>
  <div class="sidebar-bottom"><div class="avatar"><?=htmlspecialchars($initial)?></div><div><strong><?=htmlspecialchars($u['name'])?></strong><p><?=$isAdmin?'Admin':'Student Account'?></p><a class="logout-link" href="logout.php"><iconify-icon icon="solar:logout-2-linear" aria-hidden="true"></iconify-icon>Keluar</a></div></div>
</div></aside>
<nav class="mobile-nav" aria-label="Navigasi">
  <a href="index.php?page=dashboard" class="<?=$page==='dashboard'?'active':''?>"><iconify-icon icon="solar:widget-5-linear" aria-hidden="true"></iconify-icon>Dashboard</a>
  <a href="index.php?page=tasks" class="<?=$page==='tasks'?'active':''?>"><iconify-icon icon="solar:checklist-minimalistic-linear" aria-hidden="true"></iconify-icon>Tugas</a>
  <a href="index.php?page=deadlines" class="<?=$page==='deadlines'?'active':''?>"><iconify-icon icon="solar:calendar-mark-linear" aria-hidden="true"></iconify-icon>Deadline</a>
  <?php if($isAdmin): ?><a href="index.php?page=admin" class="<?=$page==='admin'?'active':''?>"><iconify-icon icon="solar:shield-user-linear" aria-hidden="true"></iconify-icon>Admin</a><?php endif; ?>
  <a href="logout.php" class="logout"><iconify-icon icon="solar:logout-2-linear" aria-hidden="true"></iconify-icon>Keluar</a>
</nav>
<main class="main">
<header class="topbar"><div><p class="eyebrow">Student workspace</p><h1 class="split"><?=htmlspecialchars($titles[$page])?></h1><p class="page-description"><?=htmlspecialchars($descriptions[$page])?></p></div><div class="date-chip"><iconify-icon icon="solar:calendar-linear" aria-hidden="true"></iconify-icon><span id="today"></span></div></header>
<section id="reminder" class="reminder hidden" role="status" aria-live="polite">
  <span class="reminder-icon"><iconify-icon icon="solar:bell-bing-bold" aria-hidden="true"></iconify-icon></span>
  <div class="reminder-text"><strong id="reminder-title"></strong><p id="reminder-detail"></p></div>
  <div class="reminder-actions">
    <button type="button" id="notif-enable" class="secondary-btn hidden"><iconify-icon icon="solar:bell-linear" aria-hidden="true"></iconify-icon>Aktifkan notifikasi</button>
    <a class="text-link" href="index.php?page=deadlines">Lihat deadline <iconify-icon icon="solar:arrow-right-linear" aria-hidden="true"></iconify-icon></a>
    <button type="button" id="reminder-close" class="reminder-close" aria-label="Tutup pengingat"><iconify-icon icon="solar:close-circle-linear" aria-hidden="true"></iconify-icon></button>
  </div>
</section>

<?php if($page==='dashboard'): ?>
<section class="welcome reveal"><div><p class="welcome-label">Your personal task manager</p><h2 class="split">Halo, <em><?=htmlspecialchars($u['name'])?></em></h2><p>Atur tugasmu, selesaikan satu per satu, dan capai targetmu.</p></div>
<div class="welcome-art parallax" aria-hidden="true"><div style="position:relative">
<svg viewBox="0 0 760 380" fill="none"><path d="M380 190 L110 80 M380 190 L640 90 M380 190 L90 260 M380 190 L660 270 M380 190 L250 330 M380 190 L510 40" stroke="#8E9C75" stroke-opacity=".35"/><circle cx="380" cy="190" r="120" stroke="#F2EEE5" stroke-opacity=".08"/><circle cx="380" cy="190" r="185" stroke="#F2EEE5" stroke-opacity=".06"/></svg>
<div class="orbit-center">T.</div>
<span class="orbit-dot" style="left:14.5%;top:21%;animation-delay:0s"><iconify-icon icon="solar:book-2-linear"></iconify-icon></span>
<span class="orbit-dot" style="left:84%;top:23.7%;animation-delay:.6s"><iconify-icon icon="solar:calendar-mark-linear"></iconify-icon></span>
<span class="orbit-dot" style="left:11.8%;top:68.4%;animation-delay:1.2s"><iconify-icon icon="solar:pen-new-square-linear"></iconify-icon></span>
<span class="orbit-dot" style="left:86.8%;top:71%;animation-delay:1.8s"><iconify-icon icon="solar:clock-circle-linear"></iconify-icon></span>
<span class="orbit-dot" style="left:67%;top:10.5%;animation-delay:2.4s"><iconify-icon icon="solar:star-linear"></iconify-icon></span>
</div></div></section>
<section class="semester-panel grad-border reveal"><div><p class="welcome-label">Informasi akademik</p><h2 id="semester-display">Semester <?= (int)$u['semester'] ?></h2><p id="year-display">Tahun Akademik <?=htmlspecialchars($u['academic_year'])?></p></div>
<form id="academic-form" class="academic-form"><label for="semester">Semester</label><select id="semester"><?php for($i=1;$i<=14;$i++):?><option value="<?=$i?>" <?=$i==(int)$u['semester']?'selected':''?>>Semester <?=$i?></option><?php endfor;?></select><label for="academic-year">Tahun akademik</label><input id="academic-year" value="<?=htmlspecialchars($u['academic_year'])?>" placeholder="2026/2027" required><button class="secondary-btn">Simpan</button><span id="profile-message"></span></form></section>
<section class="stats">
<article class="stat-card grad-border reveal"><div class="stat-top"><span>Total Tugas</span><span class="stat-icon purple"><iconify-icon icon="solar:documents-linear"></iconify-icon></span></div><strong id="total-count">0</strong><p>Semua tugasmu</p></article>
<article class="stat-card grad-border reveal"><div class="stat-top"><span>Belum Selesai</span><span class="stat-icon orange"><iconify-icon icon="solar:hourglass-linear"></iconify-icon></span></div><strong id="pending-count">0</strong><p>Masih perlu dikerjakan</p></article>
<article class="stat-card grad-border reveal"><div class="stat-top"><span>Selesai</span><span class="stat-icon green"><iconify-icon icon="solar:check-circle-linear"></iconify-icon></span></div><strong id="completed-count">0</strong><p>Tugas yang sudah beres</p></article>
</section>
<section class="dashboard-grid">
<div class="task-panel grad-border reveal"><div class="section-heading"><div><h2 class="split">Tugas Terdekat</h2><p>Prioritas tugas yang perlu segera diselesaikan.</p></div><a class="text-link" href="index.php?page=deadlines">Lihat deadline <iconify-icon icon="solar:arrow-right-linear" aria-hidden="true"></iconify-icon></a></div><div id="dashboard-upcoming" class="task-items"></div><p id="dashboard-empty" class="empty-state hidden">Belum ada tugas yang perlu dikerjakan.</p></div>
<aside class="progress-panel grad-border reveal"><h2>Produktivitas</h2><p>Persentase tugas yang sudah selesai</p><div class="progress-ring" id="progress-ring"><div class="progress-inner"><strong id="progress-number">0%</strong><span>Selesai</span></div></div><p id="progress-caption" class="progress-caption">Yuk, mulai kerjakan tugas pertamamu!</p><div class="tip"><span><iconify-icon icon="solar:lightbulb-minimalistic-linear"></iconify-icon></span><div><strong>Tips hari ini</strong><p>Kerjakan tugas berdasarkan deadline terdekat agar tidak menumpuk.</p></div></div></aside>
</section>

<?php elseif($page==='tasks'): ?>
<section class="task-panel page-panel grad-border reveal">
<div class="section-heading"><div><h2 class="split">Daftar Semua Tugas</h2><p>Tambah, ubah, dan pantau status tugasmu<?=semester_ready($pdo)?' di Semester '.(int)$u['semester']:''?>.</p></div><button id="open-form" class="primary-btn"><iconify-icon icon="solar:add-circle-linear" aria-hidden="true"></iconify-icon>Tambah Tugas</button></div>
<form id="task-form" class="task-form hidden">
<label for="task-title">Nama tugas</label><input id="task-title" required maxlength="120" placeholder="Contoh: Makalah basis data">
<label for="task-category">Mata kuliah / kategori</label><input id="task-category" required maxlength="60" placeholder="Contoh: Sistem Basis Data">
<label for="task-deadline">Deadline</label><input id="task-deadline" type="date" required>
<div class="form-actions"><button type="button" id="cancel-form" class="secondary-btn">Batal</button><button id="save-task" class="primary-btn">Simpan Tugas</button></div>
</form>
<div class="filters">
<?php foreach(['all'=>'Semua','pending'=>'Belum selesai','completed'=>'Selesai'] as $key=>$label): ?>
<a class="filter-btn <?=$filter===$key?'active':''?>" href="<?=htmlspecialchars(tasks_url(['filter'=>$key,'hal'=>1]))?>"><?=$label?></a>
<?php endforeach; ?>
</div>
<?php if(!$taskRows): ?>
<p class="empty-state"><?=$filter==='all'?'Belum ada tugas. Klik “Tambah Tugas” untuk mulai!':'Tidak ada tugas dengan status ini.'?></p>
<?php else: ?>
<div class="table-wrap">
<table class="task-table">
<thead><tr>
<th scope="col" class="col-check"><span class="sr-only">Selesai</span></th>
<?=sort_link('judul','Tugas')?>
<?=sort_link('kategori','Mata kuliah')?>
<?=sort_link('deadline','Deadline')?>
<?=sort_link('status','Status')?>
<th scope="col" class="col-actions"><span class="sr-only">Aksi</span></th>
</tr></thead>
<tbody>
<?php foreach($taskRows as $t): $done=(int)$t['completed']===1; ?>
<tr class="task-row<?=$done?' completed':''?>" data-id="<?=(int)$t['id']?>" data-title="<?=htmlspecialchars($t['title'])?>" data-category="<?=htmlspecialchars($t['category'])?>" data-deadline="<?=htmlspecialchars($t['deadline'])?>" data-completed="<?=$done?1:0?>">
<td class="col-check"><input type="checkbox" class="task-check" aria-label="Tandai tugas selesai" <?=$done?'checked':''?>></td>
<td class="col-title" data-label="Tugas"><strong><?=htmlspecialchars($t['title'])?></strong></td>
<td data-label="Mata kuliah"><span class="category-tag"><?=htmlspecialchars($t['category'])?></span></td>
<td data-label="Deadline" class="col-deadline"><?=tanggal_indo($t['deadline'])?></td>
<td data-label="Status"><span class="status-tag<?=$done?' done':''?>"><?=$done?'Selesai':'Belum selesai'?></span></td>
<td class="col-actions"><div class="task-actions"><button type="button" class="edit-btn"><iconify-icon icon="solar:pen-2-linear" aria-hidden="true"></iconify-icon>Edit</button><button type="button" class="delete-btn" aria-label="Hapus tugas"><iconify-icon icon="solar:trash-bin-minimalistic-linear" aria-hidden="true"></iconify-icon></button></div></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<?php if($totalRows>0): ?>
<div class="pager-bar">
<p class="pager-info">Menampilkan <?=$firstRow?>–<?=$lastRow?> dari <?=$totalRows?> tugas</p>
<?php if($totalPages>1): ?>
<nav class="pager" aria-label="Halaman">
<?php if($currentPage>1): ?><a class="pager-btn" href="<?=htmlspecialchars(tasks_url(['hal'=>$currentPage-1]))?>">‹ Sebelumnya</a><?php else: ?><span class="pager-btn disabled">‹ Sebelumnya</span><?php endif; ?>
<?php for($i=1;$i<=$totalPages;$i++): ?>
<?php if($i===$currentPage): ?><span class="pager-num current" aria-current="page"><?=$i?></span><?php else: ?><a class="pager-num" href="<?=htmlspecialchars(tasks_url(['hal'=>$i]))?>"><?=$i?></a><?php endif; ?>
<?php endfor; ?>
<?php if($currentPage<$totalPages): ?><a class="pager-btn" href="<?=htmlspecialchars(tasks_url(['hal'=>$currentPage+1]))?>">Berikutnya ›</a><?php else: ?><span class="pager-btn disabled">Berikutnya ›</span><?php endif; ?>
</nav>
<?php endif; ?>
</div>
<?php endif; ?>
</section>

<?php elseif($page==='admin'): ?>
<section class="stats">
<article class="stat-card grad-border reveal"><div class="stat-top"><span>Total Akun</span><span class="stat-icon purple"><iconify-icon icon="solar:users-group-rounded-linear"></iconify-icon></span></div><strong><?=$totalUsers?></strong><p>Semua pengguna terdaftar</p></article>
<article class="stat-card grad-border reveal"><div class="stat-top"><span>Total Tugas</span><span class="stat-icon orange"><iconify-icon icon="solar:documents-linear"></iconify-icon></span></div><strong><?=$totalTasks?></strong><p>Tugas dari semua pengguna</p></article>
<article class="stat-card grad-border reveal"><div class="stat-top"><span>Admin</span><span class="stat-icon green"><iconify-icon icon="solar:shield-user-linear"></iconify-icon></span></div><strong><?=$totalAdmins?></strong><p>Akun dengan akses admin</p></article>
</section>
<section class="task-panel page-panel grad-border reveal">
<div class="section-heading"><div><h2 class="split">Daftar Pengguna</h2><p>Lihat semua akun dan jumlah tugasnya. Menghapus akun ikut menghapus semua tugasnya.</p></div></div>
<?php if($flash): ?><p class="<?=$flash[0]==='success'?'success-message':'error'?>" role="status"><?=htmlspecialchars($flash[1])?></p><?php endif; ?>
<div class="table-wrap">
<table class="task-table admin-table">
<thead><tr><th scope="col">Nama</th><th scope="col">Email</th><th scope="col">Semester</th><th scope="col">Tugas</th><th scope="col">Bergabung</th><th scope="col" class="col-actions"><span class="sr-only">Aksi</span></th></tr></thead>
<tbody>
<?php foreach($users as $r): $self=(int)$r['id']===(int)$_SESSION['user_id']; $adm=$r['role']==='admin'; ?>
<tr class="admin-row">
<td class="col-title" data-label="Nama"><strong><?=htmlspecialchars($r['name'])?></strong><?php if($adm): ?> <span class="status-tag done">Admin</span><?php endif; ?><?php if($self): ?> <span class="category-tag">Kamu</span><?php endif; ?></td>
<td data-label="Email" class="col-email"><?=htmlspecialchars($r['email'])?></td>
<td data-label="Semester">Semester <?=(int)$r['semester']?></td>
<td data-label="Tugas"><?=(int)$r['total']?> tugas <span class="muted-note">(<?=(int)$r['done']?> selesai)</span></td>
<td data-label="Bergabung"><?=htmlspecialchars($r['joined'])?></td>
<td class="col-actions"><?php if(!$self && !$adm): ?>
<form method="post" action="index.php?page=admin" class="admin-delete" data-name="<?=htmlspecialchars($r['name'])?>" onsubmit="return confirm('Hapus akun ' + this.dataset.name + ' beserta semua tugasnya? Tindakan ini tidak bisa dibatalkan.')">
<input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf_token())?>"><input type="hidden" name="user_id" value="<?=(int)$r['id']?>">
<button type="submit" class="delete-btn" aria-label="Hapus akun <?=htmlspecialchars($r['name'])?>"><iconify-icon icon="solar:trash-bin-minimalistic-linear" aria-hidden="true"></iconify-icon></button>
</form>
<?php else: ?><span class="muted-note">—</span><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
</section>

<?php else: ?>
<section class="task-panel page-panel grad-border reveal">
<div class="section-heading"><div><h2 class="split">Urutan Deadline</h2><p>Tugas diurutkan dari tanggal paling dekat.</p></div><a class="secondary-btn link-button" href="index.php?page=tasks">Kelola tugas</a></div>
<div id="deadline-items" class="task-items"></div><p id="deadline-empty" class="empty-state hidden">Belum ada tugas yang menunggu deadline.</p>
</section>
<?php endif; ?>
<footer>© <?=date('Y')?> TaskMate · Made for students.</footer>
</main>
</div>
</body></html>
