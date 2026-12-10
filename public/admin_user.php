<?php
/**
 * 職員マスタ保守（管理者のみ）。
 *
 * user_id は電子カルテの職員IDをそのまま使う。入力者の記録はこのIDで残るため、
 * 退職・異動時は削除ではなく「無効」にする（過去の記録の追跡を残すため）。
 */
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/repository.php';
require_once __DIR__ . '/../src/users.php';
require_once __DIR__ . '/../src/staff_db.php';

$user = require_login();
if (!has_role($user, 'admin')) {
    http_response_code(403);
    page_header('権限がありません', $user);
    flash('職員マスタは管理者のみ利用できます。', 'error');
    page_footer();
    exit;
}

$roles    = user_roles();
$messages = [];
$preview  = null;   // CSVの確認画面に出す内容

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $now    = date('Y-m-d H:i:s');

    // ---- CSVで一括登録（まず確認画面、次に登録） ----------------------------
    // 見出し付きCSV（電子カルテID・氏名・部署・役割）と、電子カルテの職員一覧（1行目が「発行日」）の両方を読む
    if ($action === 'csv_preview') {
        $f = $_FILES['csv'] ?? null;
        unset($_SESSION['csv_emr'], $_SESSION['csv_import']);
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || is_array($f['error'])) {
            $messages[] = ['CSVファイルを選んでください。', 'error'];
        } elseif ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] > 2 * 1024 * 1024) {
            $messages[] = ['CSVを受け取れませんでした（2MBまで）。', 'error'];
        } else {
            // 電子カルテの職員一覧（1行目が「発行日」）→ だめなら見出し付きCSV。
            // 見出し付きでも部署の列が電子カルテの部署名なら、電子カルテの職員一覧として対応表へ回す
            $emr = users_read_emr_csv($f['tmp_name']);
            $csv = null;
            if ($emr === null) {
                $csv = users_read_csv($f['tmp_name']);
                if ($csv['error'] === null) {
                    $emr = users_csv_as_emr($csv['rows'], all_depts(false));
                }
            }
            if ($emr !== null) {
                $preview = csv_emr_start($emr, !empty($_POST['deactivate_missing']), $user['user_id'], $messages);
            } elseif ($csv['error'] !== null) {
                $messages[] = [$csv['error'], 'error'];
            } else {
                $preview = csv_build_preview($csv['rows'], !empty($_POST['deactivate_missing']), $user['user_id']);
            }
        }
    }

    // 電子カルテシステム（NEWTONS2.0 の SQL Server）の職員テーブルから直接読む。CSV と同じ確認画面へ回す（src/staff_db.php）
    if ($action === 'db_preview') {
        unset($_SESSION['csv_emr'], $_SESSION['csv_import']);
        $preview = csv_emr_start(staff_db_read(), !empty($_POST['deactivate_missing']), $user['user_id'], $messages);
    }

    // 読む先の設定（電子カルテシステムのどのテーブル・どの列から職員を読むか）。列を読んで見本を見る／保存する
    if ($action === 'db_setup_try' || $action === 'db_setup_save') {
        $dbSet = [];
        $in    = is_array($_POST['s'] ?? null) ? $_POST['s'] : [];
        foreach (staff_db_setting_keys() as $k) {
            $dbSet[$k] = is_string($in[$k] ?? null) ? trim(mb_substr($in[$k], 0, 128)) : '';
        }
        if ($dbSet['table'] === '') {
            $dbSet['table'] = 'Userm';
        }
        try {
            $pdo     = staff_db_connect(staff_db_conf());
            $dbTable = staff_db_table($pdo, $dbSet['table']);
            $dnTable = $dbSet['dn_table'] !== '' ? staff_db_table($pdo, $dbSet['dn_table']) : null;
            if ($dbTable === null) {
                $messages[] = ["電子カルテシステムにテーブル「{$dbSet['table']}」が見つかりません。", 'error'];
            } else {
                // Userm で列がまだ1つも選ばれていなければ、ユーザーマスタ定義の列を最初から選んでおく
                if (strcasecmp(substr((string)strrchr('.' . $dbTable['name'], '.'), 1), 'Userm') === 0
                    && $dbSet['id_col'] === '' && $dbSet['name_col'] === '' && $dbSet['dept_col'] === '') {
                    foreach (staff_db_userm_defaults() as $k => $v) {
                        if (in_array($k, ['flag_pos', 'flag_val'], true) || array_key_exists($v, $dbTable['columns'])) {
                            $dbSet[$k] = $v;
                        }
                    }
                    if ($dbSet['flag_col'] === '') {
                        $dbSet['flag_pos'] = $dbSet['flag_val'] = '';
                    }
                }
                if ($dbSet['dn_table'] !== '' && $dnTable === null) {
                    $messages[] = ["部署名を引く表「{$dbSet['dn_table']}」が見つかりません。", 'error'];
                } elseif ($dbSet['id_col'] !== '' && $dbSet['name_col'] !== '' && $dbSet['dept_col'] !== ''
                          && ($dbSet['dn_table'] === '' || ($dbSet['dn_code'] !== '' && $dbSet['dn_name'] !== ''))) {
                    $dbSample = staff_db_sample($pdo, $dbSet);
                    if ($dbSample['error'] !== null) {
                        $messages[] = [$dbSample['error'], 'error'];
                    } else {
                        // 登録済みの職員IDと何人一致するか（Tantocd が電子カルテから渡される職員IDと同じかを確かめる）
                        $known = array_flip(array_map('strval', array_column(db_all('SELECT user_id FROM m_user'), 'user_id')));
                        $dbSample['match'] = 0;
                        foreach ($dbSample['ids'] as $sid) {
                            if (isset($known[trim(mb_convert_kana($sid, 'as', 'UTF-8'))])) {
                                $dbSample['match']++;
                            }
                        }
                        if ($action === 'db_setup_save') {
                            staff_db_settings_save($dbSet);
                            $messages[] = ["読む先を保存しました（{$dbTable['name']}・{$dbSample['count']}人）。「電子カルテシステムから読み込む」で読み込めます。", 'ok'];
                        }
                    }
                } elseif ($action === 'db_setup_save') {
                    $messages[] = ['職員ID・氏名・部署の列（部署名を引く表を使うときは、そのコードの列と名称の列も）を選んでください。', 'error'];
                }
            }
        } catch (Throwable $e) {
            $messages[] = ['電子カルテシステムにつながりません：' . $e->getMessage(), 'error'];
        }
    }

    // 電子カルテの部署名の対応を変えて、確認画面を作り直す（ファイルは選び直さない）
    if ($action === 'csv_remap') {
        $emr = $_SESSION['csv_emr'] ?? null;
        if ($emr === null) {
            $messages[] = ['確認画面の内容が見つかりません。もう一度CSVを選んでください。', 'error'];
        } else {
            $depts = all_depts(false);
            $names = array_keys($emr['map']);
            foreach ((array)($_POST['map'] ?? []) as $i => $deptId) {
                if (isset($names[(int)$i]) && is_string($deptId) && isset($depts[$deptId])) {
                    $emr['map'][$names[(int)$i]] = $deptId;
                }
            }
            foreach ((array)($_POST['role'] ?? []) as $i => $r) {
                if (isset($names[(int)$i]) && is_string($r) && ($r === 'keep' || isset($roles[$r]))) {
                    $emr['roles'][$names[(int)$i]] = $r;
                }
            }
            $_SESSION['csv_emr'] = $emr;
            $preview = csv_build_preview(emr_rows_to_users($emr['rows'], $emr['map'], $emr['roles']), $emr['deactivate'], $user['user_id']);
        }
    }

    if ($action === 'csv_commit') {
        $imp = $_SESSION['csv_import'] ?? null;
        if (!$imp || !hash_equals($imp['token'], (string)($_POST['token'] ?? ''))) {
            $messages[] = ['確認画面の内容が見つかりません。もう一度CSVを選んでください。', 'error'];
        } else {
            unset($_SESSION['csv_import'], $_SESSION['csv_emr']);
            $depts = all_depts(false);
            $cnt = ['new' => 0, 'update' => 0, 'same' => 0, 'off' => 0];
            $pdo = db();
            $pdo->beginTransaction();
            try {
                if (!empty($imp['emr_map'])) {
                    emr_dept_map_save($imp['emr_map']);    // 確かめた対応表を先に保存する（次回からこれが出る）
                    emr_role_map_save($imp['emr_roles'] ?? []);
                }
                foreach ($imp['rows'] as $row) {
                    [$row2, $err] = user_validate($row, $depts);   // 確認画面から時間がたっても部署が消えていないか
                    if ($err !== null) {
                        continue;
                    }
                    $kind = user_plan($row2, $depts)['kind'];
                    if ($kind === 'same') {
                        $cnt['same']++;
                        continue;
                    }
                    user_apply($row2);
                    $cnt[$kind]++;
                }
                foreach ($imp['deactivate'] as $id) {
                    if ($id !== $user['user_id']) {
                        $cnt['off'] += db_exec('UPDATE m_user SET is_active = 0, updated_at = ? WHERE user_id = ? AND is_active = 1',
                                               [$now, $id]);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            error_log("職員CSV一括登録: 新規{$cnt['new']} 更新{$cnt['update']} 無効化{$cnt['off']} by {$user['user_id']}");
            $messages[] = ["新規 {$cnt['new']}人・更新 {$cnt['update']}人・変更なし {$cnt['same']}人"
                . ($cnt['off'] ? "・無効にした {$cnt['off']}人" : '') . ' を登録しました。', 'ok'];
        }
    }

    if ($action === 'add') {
        $id   = trim((string)($_POST['user_id'] ?? ''));
        $name = trim((string)($_POST['user_name'] ?? ''));
        $dept = (string)($_POST['dept_id'] ?? '');
        $role = (string)($_POST['role'] ?? 'entry');
        $pw   = (string)($_POST['password'] ?? '');

        if ($id === '' || $name === '') {
            $messages[] = ['職員IDと氏名は必須です。', 'error'];
        } elseif (!preg_match('/^[\w.\-]{1,32}$/', $id)) {
            $messages[] = ['職員IDは半角英数字・ハイフン・ピリオド・アンダースコアで32文字までです。', 'error'];
        } elseif (!isset(all_depts(false)[$dept])) {
            $messages[] = ['部署の指定が不正です。', 'error'];
        } elseif (!isset($roles[$role])) {
            $messages[] = ['役割の指定が不正です。', 'error'];
        } elseif (db_row('SELECT user_id FROM m_user WHERE user_id = ?', [$id])) {
            $messages[] = ["職員ID「{$id}」は既に登録されています。", 'error'];
        } else {
            db_exec('INSERT INTO m_user (user_id,user_name,dept_id,role,password_hash,is_active,created_at,updated_at)
                     VALUES (?,?,?,?,?,1,?,?)',
                    [$id, $name, $dept, $role, $pw === '' ? null : password_hash($pw, PASSWORD_DEFAULT), $now, $now]);
            $messages[] = ["{$name}（{$id}）を登録しました。", 'ok'];
        }
    }

    if ($action === 'update') {
        $n = 0;
        foreach ($_POST['u'] ?? [] as $id => $u) {
            $dept = (string)($u['dept_id'] ?? '');
            $role = (string)($u['role'] ?? 'entry');
            if (!isset(all_depts(false)[$dept]) || !isset($roles[$role])) {
                continue;
            }
            db_exec('UPDATE m_user SET user_name = ?, dept_id = ?, role = ?, is_active = ?, updated_at = ?
                      WHERE user_id = ?',
                    [trim((string)($u['user_name'] ?? '')), $dept, $role,
                     empty($u['is_active']) ? 0 : 1, $now, $id]);
            $n++;
        }
        $messages[] = ["一覧の {$n}人 を保存しました。", 'ok'];
    }

    // ---- 職員をすべて削除（CSVで取り込み直す前に）。作業中の管理者本人は残す。消す前に必ずバックアップ ----
    // 入力の記録・変更履歴・閲覧履歴は職員IDだけを持つので、同じIDで取り込み直せば名前は戻る
    if ($action === 'delete_all') {
        if (trim((string)($_POST['confirm'] ?? '')) !== '削除') {
            $messages[] = ['確認の欄に「削除」と入れてから押してください。職員は消していません。', 'error'];
        } else {
            $bk = users_backup_sql();
            if ($bk['error'] !== null) {
                $messages[] = ['バックアップを取れなかったので、削除していません：' . $bk['error'], 'error'];
            } else {
                $n = db_exec('DELETE FROM m_user WHERE user_id <> ?', [$user['user_id']]);
                unset($_SESSION['csv_emr'], $_SESSION['csv_import']);
                $messages[] = ["職員を{$n}人削除しました（あなた（{$user['user_id']}）だけ残しています）。続けて「CSVで一括登録」で取り込んでください。"
                    . "　バックアップ：{$bk['path']}（元に戻すときは php db\\tools\\run_sql.php でこのファイルを流す）", 'ok'];
            }
        }
    }

    if ($action === 'reset_pw') {
        $id = (string)($_POST['user_id'] ?? '');
        $pw = (string)($_POST['password'] ?? '');
        if ($pw === '') {
            // 空にすると予備ログインを無効にする（電子カルテ経由のみになる）
            db_exec('UPDATE m_user SET password_hash = NULL, updated_at = ? WHERE user_id = ?', [$now, $id]);
            $messages[] = ["{$id} の予備ログインを無効にしました。", 'ok'];
        } elseif (mb_strlen($pw) < 8) {
            $messages[] = ['パスワードは8文字以上にしてください。', 'error'];
        } else {
            db_exec('UPDATE m_user SET password_hash = ?, updated_at = ? WHERE user_id = ?',
                    [password_hash($pw, PASSWORD_DEFAULT), $now, $id]);
            $messages[] = ["{$id} のパスワードを変更しました。", 'ok'];
        }
    }
}

/**
 * CSVの行（[行番号, ['user_id','user_name','dept_id','role']]）から確認画面の内容を作り、
 * 登録に使う行をセッションに置く。
 */
function csv_build_preview(array $rows, bool $deactivate, string $selfId): array
{
    $depts   = all_depts(false);
    $preview = ['new' => [], 'update' => [], 'same' => 0, 'errors' => [], 'deactivate' => [], 'warn' => []];
    $valid   = [];
    foreach ($rows as [$line, $u]) {
        [$row, $err] = user_validate($u, $depts);
        if ($err === null && isset($valid[$row['user_id']])) {
            $err = "職員ID「{$row['user_id']}」がCSVの中で重なっています（{$valid[$row['user_id']]['line']}行目）";
        }
        if ($err !== null) {
            $preview['errors'][] = [$line, trim((string)($u['user_id'] ?? '')), trim((string)($u['user_name'] ?? '')), $err];
            continue;
        }
        $plan = user_plan($row, $depts);
        $valid[$row['user_id']] = $row + ['line' => $line];
        // 管理者・医事課の人が部署を移った（役割はそのまま）。権限を外し忘れないよう知らせる
        $cur = db_row('SELECT dept_id, role FROM m_user WHERE user_id = ?', [$row['user_id']]);
        if ($cur && $row['role'] === null && in_array($cur['role'], ['admin', 'ijika'], true) && $cur['dept_id'] !== $row['dept_id']) {
            $preview['warn'][] = "{$row['user_name']}（{$row['user_id']}）は部署が "
                . ($depts[$cur['dept_id']]['dept_name'] ?? $cur['dept_id']) . ' → ' . $depts[$row['dept_id']]['dept_name']
                . ' に変わりますが、役割は' . user_roles()[$cur['role']] . 'のままです。必要なら下の一覧で役割を変えてください。';
        }
        if ($plan['kind'] === 'same') {
            $preview['same']++;
        } else {
            $preview[$plan['kind']][] = [$row, $plan['changes']];
        }
    }
    if ($deactivate) {
        foreach (db_all('SELECT user_id, user_name FROM m_user WHERE is_active = 1 ORDER BY user_id') as $x) {
            // 自分自身は無効にしない（作業中に入れなくなるため）
            if (!isset($valid[$x['user_id']]) && $x['user_id'] !== $selfId) {
                $preview['deactivate'][] = $x;
            }
        }
    }
    $_SESSION['csv_import'] = [
        'token'      => bin2hex(random_bytes(16)),
        'rows'       => array_values(array_map(fn($r) => array_diff_key($r, ['line' => 1]), $valid)),
        'deactivate' => array_column($preview['deactivate'], 'user_id'),
        'emr_map'    => $_SESSION['csv_emr']['map'] ?? null,
        'emr_roles'  => $_SESSION['csv_emr']['roles'] ?? null,
    ];
    return $preview;
}

/**
 * 確認画面の「この内容で登録する」ボタン。人数が多いと一覧の下まで行かないので、一覧の上と下の両方に出す。
 */
function csv_commit_form(array $preview): void
{
    if (!$preview['new'] && !$preview['update'] && !$preview['deactivate']) {
        echo '<p>登録・更新する職員はありません。 <a href="admin_user.php">職員の一覧に戻る</a></p>';
        return;
    }
    $label = 'この内容で登録する（新規 ' . count($preview['new']) . '人・更新 ' . count($preview['update']) . '人'
        . ($preview['deactivate'] ? '・無効 ' . count($preview['deactivate']) . '人' : '') . '）';
    ?>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="csv_commit">
  <input type="hidden" name="token" value="<?= h($_SESSION['csv_import']['token'] ?? '') ?>">
  <p class="actions"><button type="submit" class="primary"><?= h($label) ?></button>
    <a href="admin_user.php">やめる</a></p>
</form>
<?php
}

/**
 * 電子カルテの職員一覧から確認画面を作り始める。部署名の対応表は、保存済みのもの＋初めての部署は候補。
 * サーバの準備（マスタの流し直し・003）が済んでいなければ理由を $messages に積んで null。
 */
function csv_emr_start(array $emr, bool $deactivate, string $me, array &$messages): ?array
{
    $depts = all_depts(false);
    if ($emr['error'] !== null) {
        $messages[] = [$emr['error'], 'error'];
        return null;
    }
    if (!isset($depts[DEPT_VIEW_ONLY])) {
        // マスタを流し直していないサーバ。候補の「その他」が選べず、先頭の部署が選ばれてしまうので止める
        $messages[] = ['部署マスタに「その他（閲覧のみ）」がありません。サーバでマスタを流し直してから、もう一度CSVを選んでください'
            . '（C:\\php\\php db\\tools\\build_seed.php → C:\\php\\php db\\tools\\run_sql.php db\\seed_master.sql）。', 'error'];
        return null;
    }
    if (!users_has_emr_dept()) {
        $messages[] = ['職員マスタに「電子カルテの部署名」の列がありません。サーバで db\\migrations\\003_user_emr_dept.sql を流してから、'
            . 'もう一度CSVを選んでください（README の「電子カルテから開く」）。', 'error'];
        return null;
    }
    $saved     = emr_dept_map_load();
    $savedRole = emr_role_map_load();
    $map = $roleMap = [];
    foreach ($emr['rows'] as $r) {
        $ed = $r[3];
        if (!isset($map[$ed])) {
            $map[$ed]     = isset($saved[$ed], $depts[$saved[$ed]]) ? $saved[$ed] : emr_dept_guess($ed, $depts);
            $roleMap[$ed] = $savedRole[$ed] ?? emr_role_guess($ed);
        }
    }
    $_SESSION['csv_emr'] = ['issued' => $emr['issued'], 'rows' => $emr['rows'], 'map' => $map, 'roles' => $roleMap,
                            'saved' => array_keys($saved), 'savedRole' => array_keys($savedRole),
                            'deactivate' => $deactivate, 'headed' => !empty($emr['headed'])];
    return csv_build_preview(emr_rows_to_users($emr['rows'], $map, $roleMap), $deactivate, $me);
}

/**
 * 電子カルテの職員一覧の行を、対応表で部署を置き換えて登録用の行にする。
 * 役割は部署ごとの役割。見出し付きCSVに役割の列があれば、その行の役割を優先する。
 */
function emr_rows_to_users(array $rows, array $map, array $roleMap = []): array
{
    $out = [];
    foreach ($rows as $r) {
        [$line, $id, $name, $emrDept] = $r;
        $role  = trim((string)($r[4] ?? '')) !== '' ? $r[4] : ($roleMap[$emrDept] ?? 'keep');
        $out[] = [$line, ['user_id' => $id, 'user_name' => $name, 'emr_dept' => $emrDept,
                          'dept_id' => $map[$emrDept] ?? DEPT_VIEW_ONLY,
                          'role' => $role === 'keep' ? '' : $role]];
    }
    return $out;
}

$depts = all_depts(false);
$users = db_all('SELECT u.*, (SELECT COUNT(*) FROM d_audit a WHERE a.acted_by = u.user_id) AS acts
                   FROM m_user u ORDER BY u.is_active DESC, u.dept_id, u.user_id');

page_header('職員マスタ', $user);
foreach ($messages as [$m, $k]) { flash($m, $k); }
?>
<p class="note">
  職員IDは電子カルテの職員IDをそのまま使います。入力者の記録はこのIDで残るため、
  <strong>退職・異動時は削除せず「有効」のチェックを外してください。</strong>
  削除すると過去の入力者が誰か分からなくなります。
</p>

<?php if ($preview !== null): ?>
<h2>CSVの確認（まだ登録していません）</h2>
<?php if (!empty($_SESSION['csv_emr'])): $emr = $_SESSION['csv_emr'];
    $cnt = array_count_values(array_map(fn($r) => $r[3], $emr['rows'])); ?>
<?php if (!empty($emr['headed'])): ?>
<p class="flash flash-warn">
  見出しの付いたCSVでした。部署の列が電子カルテの部署名なので、<strong>電子カルテの職員一覧として</strong>読みました（<?= count($emr['rows']) ?>人）。<br>
  <strong>Excelで保存し直したファイルは、職員IDの先頭の0が消えていることがあります</strong>（0108699 → 108699。電子カルテから開いたときに「登録されていません」になる）。
  電子カルテから出したままのファイルを選ぶのが確実です。
</p>
<?php else: ?>
<p>電子カルテの職員一覧（<?= h($emr['issued']) ?>・<?= count($emr['rows']) ?>人）を読みました。</p>
<?php endif; ?>
<h3>電子カルテの部署ごとの入力画面と役割</h3>
<p class="note">
  職員の部署は<strong>電子カルテの部署名のまま</strong>登録・表示します。ここでは、その部署の職員が<strong>どの入力画面を使えるか</strong>を決めます。
  <strong>★は今回初めて出た部署名で、名前からの候補です。必ず確かめてください。</strong>
  入力する項目の無い部署は「その他（閲覧のみ）」にします（入力はできず、病院日誌などを見るだけ）。
  決めた対応は「この内容で登録する」で保存され、次回からはそれが出ます。<br>
  「役割」を選ぶと、その部署の職員全員をその役割にします（<strong>総務課は管理者</strong>）。
  「決めない」なら、新しい人は入力者、登録済みの人は今の役割のまま（医事課・当直者などは下の一覧で個別に設定）。
  管理者・医事課の権限は、電子カルテから開いたあとパスワードを入れてから使えるので、該当する人には「PW変更」でパスワードを設定してください。
</p>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="csv_remap">
  <table class="report">
    <tr><th>電子カルテの部署名</th><th>人数</th><th>入力する画面</th><th>役割</th></tr>
    <?php $i = 0; foreach ($emr['map'] as $ed => $did): $rsel = $emr['roles'][$ed] ?? 'keep'; ?>
    <tr><td><?= in_array($ed, $emr['saved'], true) ? '' : '★' ?><?= h($ed === '' ? '（空欄）' : $ed) ?></td>
      <td class="n"><?= (int)($cnt[$ed] ?? 0) ?></td>
      <td><select name="map[<?= $i ?>]">
        <?php foreach ($depts as $id => $d): ?>
          <option value="<?= h($id) ?>"<?= $id === $did ? ' selected' : '' ?>><?= h($d['dept_name']) ?></option>
        <?php endforeach; ?></select></td>
      <td><select name="role[<?= $i++ ?>]">
        <option value="keep"<?= $rsel === 'keep' ? ' selected' : '' ?>>決めない（今のまま）</option>
        <?php foreach ($roles as $r => $lab): ?>
          <option value="<?= h($r) ?>"<?= $r === $rsel ? ' selected' : '' ?>><?= h($lab) ?></option>
        <?php endforeach; ?></select></td></tr>
    <?php endforeach; ?>
  </table>
  <p class="actions"><button type="submit">対応を変えて確認し直す</button></p>
</form>
<?php endif; ?>
<p>
  新規 <strong><?= count($preview['new']) ?></strong>人・
  更新 <strong><?= count($preview['update']) ?></strong>人・
  変更なし <?= (int)$preview['same'] ?>人・
  エラー <strong><?= count($preview['errors']) ?></strong>行
  <?php if ($preview['deactivate']): ?>・無効にする <strong><?= count($preview['deactivate']) ?></strong>人<?php endif; ?>
</p>
<?php csv_commit_form($preview); ?>
<?php if ($preview['warn']): ?>
  <div class="flash flash-warn"><strong>確かめてください</strong><ul>
  <?php foreach ($preview['warn'] as $w): ?><li><?= h($w) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<?php if ($preview['errors']): ?>
  <div class="flash flash-error"><strong>次の行は登録しません</strong><ul>
  <?php foreach ($preview['errors'] as [$line, $id, $name, $err]): ?>
    <li><?= (int)$line ?>行目 <?= h($id) ?> <?= h($name) ?>：<?= h($err) ?></li>
  <?php endforeach; ?></ul></div>
<?php endif; ?>
<?php if ($preview['new'] || $preview['update']): ?>
<table class="report">
  <tr><th>区分</th><th>電子カルテID</th><th>氏名</th><th>部署</th><th>入力する画面</th><th>役割</th><th>変わる所</th></tr>
  <?php foreach (['new' => '新規', 'update' => '更新'] as $k => $lab): foreach ($preview[$k] as [$r, $ch]): ?>
    <tr><td><?= h($lab) ?></td><td><code><?= h($r['user_id']) ?></code></td><td><?= h($r['user_name']) ?></td>
      <td><?= h($r['emr_dept'] ?? '') ?></td>
      <td><?= h($depts[$r['dept_id']]['dept_name'] ?? $r['dept_id']) ?></td>
      <td><?= h($r['role'] === null ? ($k === 'new' ? '入力者' : '（今のまま）') : $roles[$r['role']]) ?></td>
      <td><?= h(implode('、', $ch)) ?></td></tr>
  <?php endforeach; endforeach; ?>
</table>
<?php endif; ?>
<?php if ($preview['deactivate']): ?>
  <p class="flash flash-warn">CSVに無いため無効にする職員：
    <?= h(implode('、', array_map(fn($x) => "{$x['user_name']}（{$x['user_id']}）", $preview['deactivate']))) ?></p>
<?php endif; ?>
<?php csv_commit_form($preview); ?>
<?php
// 確認画面の間は、登録済みの一覧（「一覧の変更を保存」）や新規登録を出さない。
// 取り込んだつもりで一覧の保存を押し、確認画面の内容が捨てられるのを防ぐ
page_footer();
exit;
endif; ?>

<h2>電子カルテシステムから読み込む</h2>
<?php if (staff_db_conf() !== null): ?>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="db_preview">
  <p>
    <button type="submit">電子カルテシステムから読み込む</button>
    <label><input type="checkbox" name="deactivate_missing" value="1"> 電子カルテシステムに無い職員を無効にする（退職者の整理）</label>
  </p>
  <p class="note">電子カルテシステム（NEWTONS2.0）の職員テーブルから、電子カルテID・氏名・部署名を読みます。CSV と同じ確認画面が出て、
    部署名の対応を確かめてから「登録」で入ります（入力する画面・役割は、登録済みの人は今のまま）。</p>
</form>

<?php
// 読む先の設定。POST で試した内容があればそれを、無ければ保存済みの設定を出す
$dbSet   = $dbSet ?? staff_db_settings();
$cfgSql  = trim((string)(staff_db_conf()['sql'] ?? '')) !== '';
$opts = function (?array $tbl, string $cur, bool $optional) {
    $o = $optional ? '<option value="">（使わない）</option>' : '<option value="">（選ぶ）</option>';
    foreach ($tbl['columns'] ?? [] as $c => $type) {
        $o .= '<option value="' . h($c) . '"' . ($c === $cur ? ' selected' : '') . '>' . h($c) . '（' . h($type) . '）</option>';
    }
    return $o;
};
$dbTable = $dbTable ?? null;
$dnTable = $dnTable ?? null;
?>
<h3>読む先の設定（どのテーブルのどの列から読むか）</h3>
<?php if ($cfgSql): ?>
  <p class="note">config.php の <code>staff_db.sql</code> に SELECT 文が書いてあるので、そちらで読みます（ここの設定は使いません）。</p>
<?php else: ?>
<form method="post" class="staff-db-setup">
  <?= csrf_field() ?>
  <p>
    <label>テーブル <input type="text" name="s[table]" value="<?= h($dbSet['table']) ?>" size="14"></label>
    <?php if ($dbTable): ?>
      <span class="note"><?= h($dbTable['name']) ?>（<?= count($dbTable['columns']) ?>列）</span>
    <?php else: ?>
      <span class="note">NEWTONS2.0 のユーザーマスタは Userm です（「列を読む」を押すと、ユーザーマスタ定義の列が選ばれた状態で出ます）</span>
    <?php endif; ?>
  </p>
  <?php if ($dbTable): ?>
  <table class="report">
    <tr><th>職員ID（電子カルテID）の列</th><td><select name="s[id_col]"><?= $opts($dbTable, $dbSet['id_col'], false) ?></select>
      <span class="note">Userm は Tantocd（コード）</span></td></tr>
    <tr><th>氏名の列</th><td><select name="s[name_col]"><?= $opts($dbTable, $dbSet['name_col'], false) ?></select>
      <span class="note">Userm は Tantonam（漢字名称）</span></td></tr>
    <tr><th>部署の列</th><td><select name="s[dept_col]"><?= $opts($dbTable, $dbSet['dept_col'], false) ?></select>
      <span class="note">Userm は Busyo（部署コード）</span></td></tr>
    <tr><th>退職者の印（任意）</th><td><select name="s[flag_col]"><?= $opts($dbTable, $dbSet['flag_col'], true) ?></select>
      の <input type="text" name="s[flag_pos]" value="<?= h($dbSet['flag_pos']) ?>" size="2"> 文字目が
      <input type="text" name="s[flag_val]" value="<?= h($dbSet['flag_val']) ?>" size="2"> の人を除く
      <span class="note">Userm は Yobi の5文字目＝1 が退職者</span></td></tr>
    <tr><th>退職日の列（任意）</th><td><select name="s[retire_col]"><?= $opts($dbTable, $dbSet['retire_col'], true) ?></select>
      <span class="note">選ぶと、退職日が空・0・今日より後の人だけ読みます</span></td></tr>
    <tr><th>絞り込み（任意）</th><td><select name="s[filter_col]"><?= $opts($dbTable, $dbSet['filter_col'], true) ?></select>
      ＝ <input type="text" name="s[filter_val]" value="<?= h($dbSet['filter_val']) ?>" size="12">
      <span class="note">例：施設コードの列 ＝ この病院のコード</span></td></tr>
    <tr><th>部署名を引く表（任意）</th><td>
      <input type="text" name="s[dn_table]" value="<?= h($dbSet['dn_table']) ?>" size="14">
      <?php if ($dnTable): ?>
        コードの列 <select name="s[dn_code]"><?= $opts($dnTable, $dbSet['dn_code'], false) ?></select>
        名称の列 <select name="s[dn_name]"><?= $opts($dnTable, $dbSet['dn_name'], false) ?></select><br>
        絞り込み <select name="s[dn_fcol]"><?= $opts($dnTable, $dbSet['dn_fcol'], true) ?></select>
        ＝ <input type="text" name="s[dn_fval]" value="<?= h($dbSet['dn_fval']) ?>" size="8">
      <?php else: ?>
        <?php foreach (['dn_code', 'dn_name', 'dn_fcol', 'dn_fval'] as $k): ?><input type="hidden" name="s[<?= h($k) ?>]" value="<?= h($dbSet[$k]) ?>"><?php endforeach; ?>
        <span class="note">部署コードを部署名にする表（名称マスタ Namef など）。表の名前を入れて「列を読む」を押すと、列を選べます</span>
      <?php endif; ?>
    </td></tr>
  </table>
  <?php else: ?>
    <?php foreach (staff_db_setting_keys() as $k): if ($k === 'table') { continue; } ?>
      <input type="hidden" name="s[<?= h($k) ?>]" value="<?= h($dbSet[$k]) ?>">
    <?php endforeach; ?>
  <?php endif; ?>
  <p class="actions">
    <button type="submit" name="action" value="db_setup_try">列を読む・見本を見る</button>
    <?php if ($dbTable): ?><button type="submit" name="action" value="db_setup_save" class="primary">この設定を保存</button><?php endif; ?>
  </p>
  <?php if (!empty($dbSample) && $dbSample['error'] === null): ?>
    <p>見本（先頭<?= count($dbSample['rows']) ?>行）　読める人数 <strong><?= (int)$dbSample['count'] ?>人</strong>
      ／退職者として除いた人数 <?= (int)$dbSample['retired'] ?>人
      ／登録済みの職員と職員IDが一致 <strong><?= (int)$dbSample['match'] ?>人</strong></p>
    <?php if ($dbSample['count'] > 0 && $dbSample['match'] === 0): ?>
      <p class="flash flash-warn">登録済みの職員と職員IDが1人も一致しません。電子カルテから開いたときに渡される職員ID（例：105894）と、
        選んだ職員IDの列の値が同じか確かめてください（違う列なら選び直す）。</p>
    <?php endif; ?>
    <table class="report">
      <tr><th>職員ID</th><th>氏名</th><th>部署</th><th>部署コード</th></tr>
      <?php foreach ($dbSample['rows'] as [$sid, $snm, $sdp, $scd]): ?>
        <tr><td><?= h((string)$sid) ?></td><td><?= h((string)$snm) ?></td><td><?= h((string)$sdp) ?></td><td><?= h((string)$scd) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <p class="note">職員IDが電子カルテのログインID（数字）、部署が部署名になっているか確かめてから「この設定を保存」を押してください。
      部署がコードのままでも読み込めます（確認画面の「部署名の対応」でコードごとに入力する画面を選びます）。ただし、当直者（総務・医事・事務）や
      外来の職員の判定は部署名で行うので、部署名を引く表を設定するのがおすすめです。</p>
  <?php endif; ?>
</form>
<?php endif; ?>
<?php else: ?>
<p class="note">config.php の <code>staff_db</code>（電子カルテシステムの接続先 dsn・user・pass）を設定すると、
  ここから職員を直接読み込めます（どのテーブルのどの列を読むかは、設定後にこの画面で選びます）。</p>
<?php endif; ?>

<h2>CSVで一括登録</h2>
<form method="post" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="csv_preview">
  <p>
    <input type="file" name="csv" accept=".csv">
    <label><input type="checkbox" name="deactivate_missing" value="1"> CSVに無い職員を無効にする（退職者の整理）</label>
    <button type="submit">確認する</button>
  </p>
  <p class="note">
    1行目の見出しは <strong>電子カルテID・氏名・部署・役割</strong>（役割は空でよい。空なら新規は入力者、登録済みの人は今のまま）。
    部署は部署名（当直）でも部署ID（toutyoku）でもよい。ExcelでCSV（コンマ区切り）として保存したものをそのまま選べます。<br>
    <strong>電子カルテIDの先頭の0に注意</strong>：Excelで数値として扱うと 0108699 が 108699 になります。ID列は「文字列」にしてから入力してください。
    パスワードはCSVでは扱いません（下の一覧の「PW変更」から設定します）。<br>
    <strong>電子カルテから出した職員一覧（syokuinID.csv）もそのまま選べます</strong>（A列＝電子カルテID、E列＝氏名、F列＝部署）。
    <strong>Excelで開いて保存し直さずに</strong>選んでください（Excelで保存すると先頭の0が消えることがあります）。
  </p>
</form>

<h2>登録済みの職員</h2>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="update">
  <table class="report">
    <tr><th>職員ID</th><th>氏名</th><th>部署（電子カルテ）</th><th>入力する画面</th><th>役割</th><th>有効</th><th>予備ログイン</th><th>操作件数</th><th></th></tr>
    <?php foreach ($users as $u): ?>
      <tr class="<?= $u['is_active'] ? '' : 'inactive' ?>">
        <td><code><?= h($u['user_id']) ?></code></td>
        <td><input type="text" name="u[<?= h($u['user_id']) ?>][user_name]" size="14" value="<?= h($u['user_name']) ?>"></td>
        <td><?= h($u['emr_dept'] ?? '') ?></td>
        <td><select name="u[<?= h($u['user_id']) ?>][dept_id]">
            <?php foreach ($depts as $id => $d): ?>
              <option value="<?= h($id) ?>"<?= $id === $u['dept_id'] ? ' selected' : '' ?>><?= h($d['dept_name']) ?></option>
            <?php endforeach; ?></select></td>
        <td><select name="u[<?= h($u['user_id']) ?>][role]">
            <?php foreach ($roles as $r => $lab): ?>
              <option value="<?= h($r) ?>"<?= $r === $u['role'] ? ' selected' : '' ?>><?= h($lab) ?></option>
            <?php endforeach; ?></select></td>
        <td><input type="checkbox" name="u[<?= h($u['user_id']) ?>][is_active]" value="1" <?= $u['is_active'] ? 'checked' : '' ?>></td>
        <td><?= $u['password_hash'] ? '設定あり' : '—' ?></td>
        <td class="n"><?= (int)$u['acts'] ?></td>
        <td><a href="?pw=<?= h(urlencode($u['user_id'])) ?>">PW変更</a></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <p class="actions"><button type="submit" class="primary">一覧の変更を保存</button></p>
</form>

<h2>職員をすべて削除（CSVで取り込み直す前に）</h2>
<form method="post" class="delete-all">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="delete_all">
  <p>
    <label>確認のため「削除」と入力 <input type="text" name="confirm" size="6" autocomplete="off"></label>
    <button type="submit">職員をすべて削除</button>
  </p>
  <p class="note">
    作業しているあなた（<?= h($user['user_id']) ?>）以外の職員を、職員マスタから消します。消す前に職員マスタのバックアップ（SQL）を
    config.php の backup.dir に取ります（取れないときは消しません）。そのあと「CSVで一括登録」で取り込み直してください。<br>
    ・入力の記録・変更履歴・閲覧履歴は消えません。同じ職員IDで取り込み直せば、名前もそのまま出ます。<br>
    ・一人ひとりの「入力する画面」「役割」「予備ログインのパスワード」は消えます（取り込み直すと、部署名の対応と部署ごとの役割で決め直します）。
    部署名の対応表・部署ごとの役割は残ります。
  </p>
</form>

<?php if (!empty($_GET['pw'])): $pwId = (string)$_GET['pw']; ?>
<h2>予備ログインのパスワード変更：<?= h($pwId) ?></h2>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="reset_pw">
  <input type="hidden" name="user_id" value="<?= h($pwId) ?>">
  <p><label>新しいパスワード（8文字以上。空欄にすると予備ログインを無効化）<br>
    <input type="password" name="password" size="24"></label></p>
  <p class="actions"><button type="submit" class="primary">変更</button></p>
</form>
<?php endif; ?>

<h2>新規登録</h2>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="add">
  <table class="report">
    <tr><th>職員ID</th><td><input type="text" name="user_id" size="20" required></td></tr>
    <tr><th>氏名</th><td><input type="text" name="user_name" size="20" required></td></tr>
    <tr><th>部署</th><td><select name="dept_id">
      <?php foreach ($depts as $id => $d): ?><option value="<?= h($id) ?>"><?= h($d['dept_name']) ?></option><?php endforeach; ?>
    </select></td></tr>
    <tr><th>役割</th><td><select name="role">
      <?php foreach ($roles as $r => $lab): ?><option value="<?= h($r) ?>"><?= h($lab) ?></option><?php endforeach; ?>
    </select></td></tr>
    <tr><th>予備ログインのパスワード</th><td><input type="password" name="password" size="20">
        <span class="note">空欄なら電子カルテ経由のみ</span></td></tr>
  </table>
  <p class="actions"><button type="submit" class="primary">登録</button></p>
</form>
<?php page_footer();
