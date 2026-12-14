<?php
/**
 * 現在の利用者を特定する。
 *
 * 入力者と入力時刻を残すことが今回の要件の中核なので、
 * 「誰が操作しているか」の判定はこの1ファイルに閉じ込める。
 * 電子カルテ側の受け渡し方式が変わっても、直すのはここだけで済む。
 *
 * 【共用端末】
 * 電子カルテ端末は複数の職員が使う。前の人のセッションが残ったまま次の人が
 * 電子カルテから開くと、次の人の入力が前の人の名前で記録されてしまう。
 * そこで、URLに職員IDが付いてきたら、セッションに誰がいても必ずそのIDで入り直す。
 * あわせて、無操作が続いたセッションは切る（idle_minutes）。
 *
 * 【医事課・管理者の権限】
 * URLの職員IDは手で書き換えれば誰でも名乗れる。医事課・管理者のIDを名乗られると
 * 全部署の訂正・確定・職員マスタまで触れてしまうので、電子カルテIDだけで入った
 * 医事課・管理者は、パスワードで確かめる（elevate.php）までは入力者として扱う。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/view.php';

/** パスワードで確かめないと使えない役割。 */
const ROLES_NEED_PASSWORD = ['ijika', 'admin'];

/**
 * ログイン中の職員を返す。未ログインなら null。
 *
 * mode='emr'   … 電子カルテから渡された職員IDを受け取る。
 *                受け取った直後にセッションへ入れ、以後URLには載せない。
 *                予備ログイン（login.php）も使える。
 * mode='local' … 職員ID＋パスワードでこのシステムにログインする。
 *
 * 戻り値には次を足してある:
 *   role_real … 職員マスタ上の役割
 *   role      … 今この画面で使える役割（パスワード未確認の医事課・管理者は 'entry'）
 *   elevated  … 本来の役割で動いているか
 */
function current_user(): ?array
{
    start_session();

    $auth = cfg('auth') ?? [];
    $mode = $auth['mode'] ?? 'emr';

    // 無操作が続いたセッションは切る。電子カルテから開き直せばすぐ戻れる
    $idle = (int)($auth['idle_minutes'] ?? 30);
    if (!empty($_SESSION['user_id']) && $idle > 0 && isset($_SESSION['last_seen'])
        && time() - (int)$_SESSION['last_seen'] > $idle * 60) {
        auth_reset_session();
        $_SESSION['timed_out'] = true;
    }

    // 電子カルテからの引き継ぎ
    if ($mode === 'emr') {
        $param = $auth['emr_param'] ?? 'staffId';
        $raw   = $_GET[$param] ?? $_POST[$param] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            $id = auth_normalize_id($raw);
            if (mb_strlen($id) > 32) {
                error_log('EMRから長すぎる職員IDが渡されました ip=' . client_ip());
            } elseif (!emr_signature_ok($raw, $auth)) {
                error_log('EMRからの職員ID引き継ぎで署名検証に失敗しました');
            } else {
                if (($_SESSION['user_id'] ?? null) !== $id) {
                    // 別の人（または初めて）。前の人の状態（権限の確認・CSRFトークンなど）は捨てる
                    auth_reset_session();
                    $_SESSION['user_id'] = $id;
                    $_SESSION['via']     = 'emr';
                }
                // IDをURLから外して開き直す。ブラウザ履歴や Referer に職員IDが残るのを防ぐため
                $url = strtok($_SERVER['REQUEST_URI'] ?? 'index.php', '?');
                $qs  = $_GET;
                unset($qs[$param], $qs['sig']);
                header('Location: ' . $url . ($qs ? '?' . http_build_query($qs) : ''));
                exit;
            }
        }
    }

    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $u = db_row(
        'SELECT u.*, d.dept_name FROM m_user u
           LEFT JOIN m_dept d ON d.dept_id = u.dept_id
          WHERE u.user_id = ? AND u.is_active = 1',
        [$_SESSION['user_id']]
    );
    if ($u === null) {
        // 職員マスタに無い／無効になったIDでは通さない。何が起きたかを画面に出すため覚えておく
        $unknown = (string)$_SESSION['user_id'];
        error_log("職員マスタに無い（または無効な）職員IDで開かれました: {$unknown} ip=" . client_ip());
        auth_reset_session();
        $_SESSION['unknown_id'] = $unknown;
        return null;
    }
    $_SESSION['last_seen'] = time();

    $u['role_real'] = $u['role'];
    $u['elevated']  = true;
    // 予備ログイン（パスワードで入った）なら最初から本来の役割
    $viaEmr = $mode === 'emr' && ($_SESSION['via'] ?? 'emr') !== 'local';
    if ($viaEmr && in_array($u['role'], ROLES_NEED_PASSWORD, true) && empty($_SESSION['elevated'])) {
        $u['role']     = 'entry';
        $u['elevated'] = false;
    }
    return $u;
}

/** セッションの中身を捨て、セッションIDも作り直す（前の人の状態を持ち越さない）。 */
function auth_reset_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

/**
 * 電子カルテから来た職員IDを揃える。前後の空白を除き、全角英数字を半角にする。
 * 先頭の0は消さない（「0108699」と「108699」は別のIDとして扱う）。
 */
function auth_normalize_id(string $id): string
{
    return trim(mb_convert_kana($id, 'as', 'UTF-8'));
}

/**
 * 電子カルテから渡されたIDの検証。
 *
 * emr_secret が設定されていれば、共有シークレットによる署名を検証する。
 * 空文字なら検証しない（院内閉域網＋監査ログで担保する運用）。
 */
function emr_signature_ok(string $id, array $auth): bool
{
    $secret = $auth['emr_secret'] ?? '';
    if ($secret === '') {
        return true;
    }
    $sig = $_GET['sig'] ?? $_POST['sig'] ?? '';
    return is_string($sig) && hash_equals(hash_hmac('sha256', $id, $secret), $sig);
}

/**
 * URL に電子カルテの職員IDらしいものが付いていれば、そのパラメータ名を返す。
 * 設定の名前（auth.emr_param）に加え、よくある書き方（staffId・staff_id の大文字小文字違い）も見る。
 * 「ボタンから開いたのにログイン画面になる」ときに、原因を画面に出すために使う。
 */
function auth_emr_param_in_url(): ?string
{
    $want = strtolower((string)((cfg('auth') ?? [])['emr_param'] ?? 'staffId'));
    foreach ($_GET as $k => $v) {
        $lk = strtolower((string)$k);
        if (is_string($v) && trim($v) !== '' && ($lk === $want || in_array($lk, ['staffid', 'staff_id'], true))) {
            return (string)$k;
        }
    }
    return null;
}

/**
 * ログインしていなければ止める。
 *
 * 予備ログイン（mode=local）ならログイン画面へ。
 * 電子カルテ経由（mode=emr）なら、未登録のIDか、電子カルテから開き直してほしいかを画面に出す
 * （予備ログイン画面に黙って飛ばすと、職員マスタの登録漏れに気づけないため）。
 */
function require_login(): array
{
    $u = current_user();
    if ($u !== null) {
        access_log_record($u);
        return $u;
    }
    $auth = cfg('auth') ?? [];
    $mode = $auth['mode'] ?? 'emr';
    $got  = auth_emr_param_in_url();
    if ($mode !== 'emr') {
        if ($got !== null) {
            // 電子カルテのボタンから開かれたが、設定が local なのでIDを使えない。ログイン画面で理由を出す
            error_log("電子カルテから職員ID（{$got}）が渡されましたが、auth.mode が '{$mode}' のため使っていません");
            header('Location: login.php?emr=ignored');
        } else {
            header('Location: login.php');
        }
        exit;
    }
    $param = (string)($auth['emr_param'] ?? 'staffId');
    $wrongName = $got !== null && $got !== $param ? $got : null;
    if ($wrongName !== null) {
        error_log("電子カルテから渡されたパラメータ名（{$wrongName}）が auth.emr_param（{$param}）と違います");
    }
    $unknown  = $_SESSION['unknown_id'] ?? null;
    $timedOut = !empty($_SESSION['timed_out']);
    unset($_SESSION['unknown_id'], $_SESSION['timed_out']);

    http_response_code($unknown !== null ? 403 : 401);
    page_header($unknown !== null ? '職員マスタに登録されていません' : '電子カルテから開いてください');
    if ($unknown !== null) {
        flash("電子カルテID「{$unknown}」は、このシステムの職員マスタに登録されていないか、無効になっています。", 'error');
        echo '<p>医事課・管理者に、電子カルテID・氏名・部署を伝えて登録を依頼してください。</p>';
    } else {
        if ($wrongName !== null) {
            flash("電子カルテから職員IDが渡されましたが、パラメータ名が違います（URL は「{$wrongName}」、"
                . "config/config.php の auth.emr_param は「{$param}」）。どちらかを揃えてください。", 'error');
        }
        if ($timedOut) {
            flash('しばらく操作が無かったため終了しました。', 'info');
        }
        echo '<p>電子カルテのメニューから、もう一度このシステムを開いてください。</p>';
    }
    echo '<p class="note"><a href="login.php">予備ログイン（職員ID＋パスワード）</a></p>';
    page_footer();
    exit;
}

/**
 * 閲覧履歴を1行残す（誰が・いつ・どの画面を・どの条件で）。
 *
 * ログインが要る画面はすべて require_login() を通るので、ここ1か所で記録できる。
 * 職員ID（staffId）・署名・パスワード・CSRFトークンは残さない。
 * 記録に失敗しても画面は止めない（テーブルがまだ無いサーバでも動くように）。
 */
function access_log_record(array $u): void
{
    static $done = false;
    if ($done || PHP_SAPI === 'cli') {
        return;
    }
    $done = true;

    $auth = cfg('auth') ?? [];
    $q = $_GET;
    unset($q[$auth['emr_param'] ?? 'staffId'], $q['sig'], $q['password'], $q['_csrf']);
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'POST' && is_string($_POST['action'] ?? null)) {
        $q['action'] = $_POST['action'];      // 何をしたか（保存・提出・読み込み など）。値そのものは残さない
    }
    $query = mb_substr(urldecode(http_build_query($q)), 0, 255);

    try {
        db_exec('INSERT INTO d_access_log (acted_at, user_id, page, query, method, client_ip) VALUES (?,?,?,?,?,?)',
                [date('Y-m-d H:i:s'), $u['user_id'], mb_substr(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), 0, 64),
                 $query, substr($method, 0, 8), client_ip()]);
        // 保存期間を過ぎた行は、ときどき（約500回に1回）まとめて消す
        $keep = (int)((cfg('access_log') ?? [])['keep_days'] ?? 1095);
        if ($keep > 0 && mt_rand(1, 500) === 1) {
            db_exec('DELETE FROM d_access_log WHERE acted_at < ?', [date('Y-m-d H:i:s', time() - $keep * 86400)]);
        }
    } catch (Throwable $e) {
        error_log('閲覧履歴を記録できませんでした（db/migrations/002_access_log.sql を流したか確認）: ' . $e->getMessage());
    }
}

/** 指定した役割のいずれかを持っているか。 */
function has_role(array $user, string ...$roles): bool
{
    return in_array($user['role'], $roles, true);
}

/** 医事課または管理者か（確定操作・統計表の閲覧に使う）。 */
function is_ijika(array $user): bool
{
    return has_role($user, 'ijika', 'admin');
}

/** パスワードで確かめれば医事課・管理者の権限が使えるか（ヘッダの案内に使う）。 */
function can_elevate(array $user): bool
{
    return empty($user['elevated']) && in_array($user['role_real'] ?? '', ROLES_NEED_PASSWORD, true);
}

/** 当直者が記載する部署（外来＝日報転記・病棟・救急・当直）。入力状況ボードの案内にも使う。 */
const TOUTYOKU_DEPTS = ['gairai', 'byoto', 'kyukyu', 'toutyoku'];

/**
 * その部署の入力ができるか。
 * 自部署のみ入力可。医事課と管理者は全部署を代行入力できる（パスワード確認後）。
 *
 * 当直者＝職員マスタで電子カルテの部署が総務課・医事課・事務部の職員すべて（toutyoku_emr_dept()）。
 * それに加えて、入力する画面が当直の職員と、役割が当直者の職員。パスワード確認なしで入力できる。
 * 外来（電子カルテ日報の転記 nippo.php）・病棟・救急・当直は当直者が入力する（と医事課・管理者）。
 * 外来（日報転記）・内視鏡室・手術室は外来・手術室（外来・内視鏡室・手術室）の職員が入力する（geka_staff()。2026-12〜。外来は当直者が第一）。
 * 当直者はすべての部署の画面に入力できる（2026-12〜）。
 */
function can_edit_dept(array $user, string $deptId): bool
{
    // 当直者は、すべての部署の画面に入力できる（2026-12〜。各部署が入れていない日の代わりも当直者が入れる）
    if (is_toutyoku_staff($user)) {
        return true;
    }
    // 外来（電子カルテ日報の転記、2026-10〜）・病棟・救急（2026-11〜）は当直者が入力する。その部署の職員は閲覧のみ
    if ($deptId !== 'toutyoku' && in_array($deptId, TOUTYOKU_DEPTS, true)) {
        // 外来（日報転記）は、外来・手術室の職員も入力する（2026-12〜。電子カルテの部署「外来・手術室」）
        return is_ijika($user) || ($deptId === 'gairai' && geka_staff($user));
    }
    return is_ijika($user)
        || $user['dept_id'] === $deptId
        // 内視鏡室・手術室は、外来・手術室（外来・内視鏡室・手術室をまとめた部署）の職員が入力する（2026-12〜）
        || (in_array($deptId, ['naishikyo', 'ope'], true) && geka_staff($user))
        // 地域支援は、地域支援と訪問介護のスタッフ全員が入力する（2026-12〜）
        || ($deptId === 'zaitaku' && zaitaku_staff($user));
}

/**
 * 当直者か。入力する画面が当直（医事課・事務課は 2026-10 に当直へ統合。残っていた ijika も同じ）、役割が当直者、
 * または電子カルテの部署が総務課・医事課・事務部（toutyoku_emr_dept()）。当直者はすべての部署の画面に入力できる。
 */
function is_toutyoku_staff(array $user): bool
{
    return in_array($user['dept_id'], ['toutyoku', 'ijika'], true) || $user['role'] === 'toutyoku'
        || toutyoku_emr_dept((string)($user['emr_dept'] ?? ''));
}

/**
 * 電子カルテの部署名が当直者の部署か（総務課・医事課・事務部。2026-11〜）。
 * 医師事務（医師事務作業補助）・秘書は事務の職員でも当直者ではない。
 */
function toutyoku_emr_dept(string $emrDept): bool
{
    $n = preg_replace('/\s+/u', '', mb_convert_kana($emrDept, 'asKV', 'UTF-8'));
    if ($n === '' || mb_strpos($n, '医師事務') !== false || mb_strpos($n, '秘書') !== false) {
        return false;
    }
    foreach (['総務', '医事', '事務'] as $w) {
        if (mb_strpos($n, $w) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * 外来・手術室の職員か。部署としては 外来・内視鏡室・手術室 がまとめて「外来・手術室」（2026-12〜）。
 * 入力する画面が外来・内視鏡室・手術室のどれか、または電子カルテの部署名に「外来」「内視鏡」「手術」を含む職員。
 * 内視鏡室・手術室の両方の画面を入力する（外来の日報転記は当直者が入力する）。
 */
function geka_staff(array $user): bool
{
    if (in_array($user['dept_id'], ['gairai', 'naishikyo', 'ope'], true)) {
        return true;
    }
    $n = preg_replace('/\s+/u', '', mb_convert_kana((string)($user['emr_dept'] ?? ''), 'asKV', 'UTF-8'));
    foreach (['外来', '内視鏡', '手術'] as $w) {
        if ($n !== '' && mb_strpos($n, $w) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * 地域支援・訪問介護のスタッフか。入力する画面が地域支援、または電子カルテの部署名に「地域支援」「訪問介護」「ヘルパー」を含む職員。
 * 地域支援の画面（在宅登録・訪問介護など）を入力する（2026-12〜）。
 */
function zaitaku_staff(array $user): bool
{
    if ($user['dept_id'] === 'zaitaku') {
        return true;
    }
    $n = preg_replace('/\s+/u', '', mb_convert_kana((string)($user['emr_dept'] ?? ''), 'asKV', 'UTF-8'));
    foreach (['地域支援', '訪問介護', 'ヘルパー'] as $w) {
        if ($n !== '' && mb_strpos($n, $w) !== false) {
            return true;
        }
    }
    return false;
}

/** 当直者か（当直・外来の日報転記・病棟・救急を入力する人）。 */
function does_toutyoku(array $user): bool
{
    return can_edit_dept($user, 'toutyoku');
}

/** ログイン中の職員IDを返す（保存時の created_by / updated_by に使う）。 */
function current_user_id(): string
{
    $u = current_user();
    return $u['user_id'] ?? '';
}

/** 操作元のIPアドレス（監査ログ用）。 */
function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}
