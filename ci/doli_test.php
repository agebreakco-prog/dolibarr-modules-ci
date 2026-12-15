<?php
/*
 * CLI install test for MarginGuard + PropalExpire + PwdExpiry on a fresh Dolibarr.
 * Enables the modules, checks the MarginGuard trigger blocks a below-cost proposal for a
 * non-admin user, runs the PropalExpire cron method (dry run, then real close), then checks
 * the PwdExpiry trigger, history, expiry and login hook (ci/webcheck.sh tests the redirect over HTTP).
 * Any PHP notice/warning/deprecation raised inside custom/ fails the test.
 */
if (php_sapi_name() !== 'cli') {
	exit(1);
}
define('NOSESSION', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);

$GLOBALS['ci_problems'] = array();
set_error_handler(function ($no, $str, $file, $line) {
	if (strpos($file, '/custom/') !== false) {
		$GLOBALS['ci_problems'][] = "PHP error $no: $str in $file:$line";
		fwrite(STDERR, "MODULE PHP ERROR $no: $str in $file:$line\n");
	}
	return false;
});
register_shutdown_function(function () {
	$e = error_get_last();
	if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR))) {
		fwrite(STDERR, "FATAL: ".$e['message']." in ".$e['file'].":".$e['line']."\n");
		exit(2);
	}
});

function ci_fail($msg)
{
	fwrite(STDERR, "FAIL: $msg\n");
	exit(1);
}
function ci_ok($msg)
{
	echo "OK: $msg\n";
}

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/master.inc.php';
error_reporting(E_ALL);

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

echo "Dolibarr ".DOL_VERSION." on PHP ".PHP_VERSION."\n";

$user = new User($db);
if ($user->fetch(0, 'admin') <= 0) {
	ci_fail('cannot load admin user');
}
if (method_exists($user, 'loadRights')) {
	$user->loadRights();
} else {
	$user->getrights();
}
if (empty($langs->defaultlang)) {
	$langs->setDefaultLang('en_US');
}
$langs->loadLangs(array('main', 'admin', 'errors'));

// 1. Enable core dependencies and both modules
foreach (array('modSociete', 'modProduct', 'modPropale', 'modCommande', 'modFacture', 'modMargin', 'modCron', 'modMarginGuard', 'modPropalExpire', 'modPwdExpiry') as $mod) {
	$res = activateModule($mod);
	if (!empty($res['errors'])) {
		ci_fail("activateModule($mod): ".implode(' | ', (array) $res['errors']));
	}
	ci_ok("enabled $mod");
	// Reload constants like a new HTTP request would (activateModule skips deps only if their const is loaded)
	$conf->setValues($db);
}
$conf->setValues($db);
foreach (array('marginguard', 'propalexpire', 'pwdexpiry') as $m) {
	if (!isModEnabled($m)) {
		ci_fail("$m not enabled after activation");
	}
	if (getDolGlobalString('MAIN_MODULE_'.strtoupper($m)) !== '1') {
		ci_fail("MAIN_MODULE_".strtoupper($m)." constant missing");
	}
}
if (getDolGlobalString('MARGINGUARD_MAX_DISCOUNT') !== '15') {
	ci_fail('MARGINGUARD_MAX_DISCOUNT default not inserted');
}
if (getDolGlobalString('PROPALEXPIRE_DRY_RUN') === '') {
	ci_fail('PROPALEXPIRE_DRY_RUN default not inserted');
}
$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."cronjob WHERE methodename = 'runCron' AND objectname = 'PropalExpire'");
$obj = $db->fetch_object($resql);
if ((int) $obj->nb !== 1) {
	ci_fail('PropalExpire cron job not registered (found '.$obj->nb.')');
}
ci_ok('constants and cron job registered');

// 2. Customer + non-admin user with proposal rights
$soc = new Societe($db);
$soc->name = 'CI Customer';
$soc->client = 1;
$soc->code_client = -1;
$socid = $soc->create($user);
if ($socid <= 0) {
	ci_fail('Societe::create: '.$soc->error.' '.implode(',', $soc->errors));
}

$sales = new User($db);
$sales->login = 'cisales';
$sales->lastname = 'Sales';
$sales->firstname = 'CI';
$sales->admin = 0;
$salesid = $sales->create($user);
if ($salesid <= 0) {
	ci_fail('User::create: '.$sales->error);
}
$sales->addrights(0, 'propal');
$sales = new User($db);
$sales->fetch($salesid);
if (method_exists($sales, 'loadRights')) {
	$sales->loadRights('', 1);
} else {
	$sales->getrights('', 1);
}
if (!$sales->hasRight('propal', 'creer')) {
	// Fallback: grant the proposal rights in memory (what the user card checkbox would give)
	echo "note: addrights() did not load propal rights, setting them in memory\n";
	if (!isset($sales->rights->propal) || !is_object($sales->rights->propal)) {
		$sales->rights->propal = new stdClass();
	}
	$sales->rights->propal->lire = 1;
	$sales->rights->propal->creer = 1;
}
if (!$sales->hasRight('propal', 'creer')) {
	ci_fail('test user has no propal create right');
}
if ($sales->hasRight('marginguard', 'bypass')) {
	ci_fail('test user unexpectedly has the MarginGuard bypass right');
}

// 3. MarginGuard: below-cost line must block validation for the non-admin user
$p = new Propal($db);
$p->socid = $socid;
$p->date = dol_now();
$p->duree_validite = 1;
$pid = $p->create($user);
if ($pid <= 0) {
	ci_fail('Propal::create: '.$p->error.' '.implode(',', $p->errors));
}
// desc, pu_ht, qty, txtva, lt1, lt2, fk_product, remise, base, pu_ttc, info_bits, type, rang, special_code, parent, fournprice, pa_ht
$r = $p->addline('CI line below cost', 90, 1, 0, 0, 0, 0, 0, 'HT', 0, 0, 1, -1, 0, 0, 0, 100);
if ($r <= 0) {
	ci_fail('Propal::addline: '.$p->error);
}
$p->fetch($pid);
$res = $p->valid($sales);
$msg = $p->error.' '.implode(' / ', (array) $p->errors);
if ($res > 0) {
	ci_fail('MarginGuard did not block a below-cost proposal for a non-admin user');
}
if (strpos($msg, 'MarginGuard') === false || (strpos($msg, 'below cost') === false && strpos($msg, 'MarginGuardBelowCost') === false)) {
	ci_fail('validation failed for another reason than MarginGuard: '.$msg);
}
ci_ok('MarginGuard blocked non-admin validation: '.$msg);

// Admin must be able to validate
$p = new Propal($db);
$p->fetch($pid);
$res = $p->valid($user);
if ($res <= 0) {
	ci_fail('Admin validation failed: '.$p->error.' '.implode(' / ', (array) $p->errors));
}
ci_ok('admin validated '.$p->ref);

// A healthy proposal validates for the non-admin user
$p2 = new Propal($db);
$p2->socid = $socid;
$p2->date = dol_now();
$p2->duree_validite = 1;
$pid2 = $p2->create($user);
$p2->addline('CI line ok', 120, 1, 0, 0, 0, 0, 5, 'HT', 0, 0, 1, -1, 0, 0, 0, 100);
$p2->fetch($pid2);
if ($p2->valid($sales) <= 0) {
	ci_fail('Healthy proposal blocked: '.$p2->error.' '.implode(' / ', (array) $p2->errors));
}
ci_ok('non-admin validated healthy proposal '.$p2->ref);

// 4. PropalExpire: put both proposals 10 days past their validity end
$db->query("UPDATE ".MAIN_DB_PREFIX."propal SET fin_validite = '".$db->idate(dol_now() - 10 * 86400)."' WHERE rowid IN (".((int) $pid).",".((int) $pid2).")");

dol_include_once('/propalexpire/class/propalexpire.class.php');
if (!class_exists('PropalExpire')) {
	ci_fail('PropalExpire class not loadable');
}
dolibarr_set_const($db, 'PROPALEXPIRE_DRY_RUN', '1', 'chaine', 0, '', $conf->entity);
dolibarr_set_const($db, 'PROPALEXPIRE_GRACE_DAYS', '0', 'chaine', 0, '', $conf->entity);
$job = new PropalExpire($db);
$job->entity = $conf->entity;
$rc = $job->runCron();
echo "Dry run output: ".$job->output."\n";
if ($rc !== 0) {
	ci_fail('runCron dry run returned '.$rc);
}
if (strpos($job->output, $p->ref) === false || strpos($job->output, $p2->ref) === false) {
	ci_fail('dry run did not list both expired proposals');
}
$chk = new Propal($db);
$chk->fetch($pid);
if ((int) $chk->statut !== Propal::STATUS_VALIDATED && (int) $chk->status !== Propal::STATUS_VALIDATED) {
	ci_fail('dry run changed a proposal status');
}
ci_ok('dry run listed 2 proposals, nothing changed');

// Real run
dolibarr_set_const($db, 'PROPALEXPIRE_DRY_RUN', '0', 'chaine', 0, '', $conf->entity);
dolibarr_set_const($db, 'MAIN_DISABLE_PDF_AUTOUPDATE', '1', 'chaine', 0, '', $conf->entity);
$job = new PropalExpire($db);
$job->entity = $conf->entity;
$rc = $job->runCron();
echo "Real run output: ".$job->output."\n";
if ($rc !== 0) {
	ci_fail('runCron real run returned '.$rc);
}
foreach (array($pid, $pid2) as $id) {
	$chk = new Propal($db);
	$chk->fetch($id);
	$st = isset($chk->status) ? (int) $chk->status : (int) $chk->statut;
	if ($st !== Propal::STATUS_NOTSIGNED) {
		ci_fail($chk->ref.' status is '.$st.', expected not signed');
	}
	if (strpos((string) $chk->note_private, $chk->ref) === false && trim((string) $chk->note_private) === '') {
		ci_fail($chk->ref.' has no private note');
	}
}
ci_ok('real run closed both proposals as not signed');
dolibarr_set_const($db, 'PROPALEXPIRE_DRY_RUN', '1', 'chaine', 0, '', $conf->entity);

// 5. PwdExpiry
dol_include_once('/pwdexpiry/lib/pwdexpiry.lib.php');
dol_include_once('/pwdexpiry/class/actions_pwdexpiry.class.php');
if (!function_exists('pwdexpiry_state') || !class_exists('ActionsPwdexpiry')) {
	ci_fail('PwdExpiry lib or hook class not loadable');
}
foreach (array('pwdexpiry_user', 'pwdexpiry_history') as $t) {
	if (!$db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX.$t)) {
		ci_fail("table $t missing: ".$db->lasterror());
	}
}
if (getDolGlobalString('PWDEXPIRY_START') === '' || getDolGlobalString('PWDEXPIRY_HISTORY') !== '3') {
	ci_fail('PwdExpiry constants not inserted (START/HISTORY)');
}
require_once DOL_DOCUMENT_ROOT.'/core/class/hookmanager.class.php';
$hm = new HookManager($db);
$hm->initHooks(array('login', 'main'));
if (empty($hm->hooks['login']['pwdexpiry']) || empty($hm->hooks['main']['pwdexpiry'])) {
	ci_fail('PwdExpiry hooks not registered for contexts login and main');
}
ci_ok('PwdExpiry tables, constants and hooks registered');

// User created after activation must change at first login
$st = pwdexpiry_state($db, $sales);
if (!$st['must'] || $st['reason'] !== 'new') {
	ci_fail('new user cisales not flagged (state '.json_encode($st).')');
}
ci_ok('new user flagged: must change (new)');

$pu = new User($db);
$pu->login = 'cipwd';
$pu->lastname = 'Pwd';
$pu->firstname = 'CI';
$pu->admin = 0;
$puid = $pu->create($user);
if ($puid <= 0) {
	ci_fail('User::create cipwd: '.$pu->error);
}
function ci_pwd_user($db, $id)
{
	$u = new User($db);
	$u->fetch($id);
	return $u;
}
function ci_pwd_set($target, $actor, $pass)
{
	$r = $target->setPassword($actor, $pass);
	return (is_string($r) && $r !== '') ? 1 : (int) $r;
}

// Admin sets a password: user must change (reset)
$pu = ci_pwd_user($db, $puid);
if (ci_pwd_set($pu, $user, 'Ci-Pwd-Initial-2026') <= 0) {
	ci_fail('admin setPassword failed: '.$pu->error.' '.implode(',', $pu->errors));
}
$st = pwdexpiry_state($db, ci_pwd_user($db, $puid));
if (!$st['must'] || $st['reason'] !== 'reset') {
	ci_fail('admin reset did not flag the user (state '.json_encode($st).')');
}
ci_ok('admin reset flags the user (reset)');

// The user changes their own password: flag cleared, date recorded
$pu = ci_pwd_user($db, $puid);
if (ci_pwd_set($pu, $pu, 'Ci-Pwd-Own-First-2026') <= 0) {
	ci_fail('self setPassword failed: '.$pu->error.' '.implode(',', $pu->errors));
}
$st = pwdexpiry_state($db, ci_pwd_user($db, $puid));
if ($st['must'] || empty($st['last'])) {
	ci_fail('self change did not clear the flag (state '.json_encode($st).')');
}
ci_ok('self change clears the flag');

// Reuse of the current and of an older password is refused
foreach (array('Ci-Pwd-Own-First-2026', 'Ci-Pwd-Initial-2026') as $old) {
	// setPassword() returns 0 without calling triggers when the UPDATE changes no row
	// (same hash and same flagdelsessionsbefore second), so let the clock move first
	sleep(2);
	$pu = ci_pwd_user($db, $puid);
	$r = ci_pwd_set($pu, $pu, $old);
	$msg = $pu->error.' '.implode(' / ', (array) $pu->errors);
	if ($r > 0) {
		ci_fail('reused password accepted: '.$old);
	}
	if (strpos($msg, 'already used') === false && strpos($msg, 'PwdExpiryErrReused') === false) {
		ci_fail('reuse refused for another reason (r='.$r.', pwd '.$old.'): '.$msg);
	}
}
ci_ok('history refuses the last passwords');
$pu = ci_pwd_user($db, $puid);
if (ci_pwd_set($pu, $pu, 'Ci-Pwd-Own-Second-2026') <= 0) {
	ci_fail('fresh password refused: '.$pu->error.' '.implode(',', $pu->errors));
}
ci_ok('fresh password accepted');

// Expiry after 90 days
dolibarr_set_const($db, 'PWDEXPIRY_MAX_DAYS', '90', 'chaine', 0, '', $conf->entity);
$db->query("UPDATE ".MAIN_DB_PREFIX."pwdexpiry_user SET date_change = '".$db->idate(dol_now() - 85 * 86400)."' WHERE fk_user = ".((int) $puid));
$st = pwdexpiry_state($db, ci_pwd_user($db, $puid));
if ($st['must'] || $st['days_left'] === null || $st['days_left'] > 5 || $st['days_left'] < 3) {
	ci_fail('85-day-old password state wrong: '.json_encode($st));
}
$db->query("UPDATE ".MAIN_DB_PREFIX."pwdexpiry_user SET date_change = '".$db->idate(dol_now() - 100 * 86400)."' WHERE fk_user = ".((int) $puid));
$st = pwdexpiry_state($db, ci_pwd_user($db, $puid));
if (!$st['must'] || $st['reason'] !== 'expired') {
	ci_fail('100-day-old password not expired: '.json_encode($st));
}
ci_ok('expiry: warning at 85 days, expired at 100 days');

// Login hook: landing page set for a Dolibarr login, not for an external login
$h = new ActionsPwdexpiry($db);
$act = '';
$pu = ci_pwd_user($db, $puid);
$h->afterLogin(array('dol_authmode' => 'ldap'), $pu, $act, $hm);
if (!empty($pu->conf->MAIN_LANDING_PAGE)) {
	ci_fail('afterLogin acted on an LDAP login');
}
$h->afterLogin(array('dol_authmode' => 'dolibarr'), $pu, $act, $hm);
if (empty($pu->conf->MAIN_LANDING_PAGE) || $pu->conf->MAIN_LANDING_PAGE !== '/pwdexpiry/changepassword.php') {
	ci_fail('afterLogin did not set the change page as landing page');
}
ci_ok('afterLogin sends an expired user to the change page');

// Exempt login
dolibarr_set_const($db, 'PWDEXPIRY_EXEMPT_LOGINS', 'someone, CIPWD', 'chaine', 0, '', $conf->entity);
$st = pwdexpiry_state($db, ci_pwd_user($db, $puid));
if ($st['must'] || $st['reason'] !== 'exempt') {
	ci_fail('exempt login still flagged: '.json_encode($st));
}
dolibarr_del_const($db, 'PWDEXPIRY_EXEMPT_LOGINS', $conf->entity);
dolibarr_set_const($db, 'PWDEXPIRY_MAX_DAYS', '0', 'chaine', 0, '', $conf->entity);
ci_ok('exempt login skipped');

// Leave cipwd with an admin-set password for the HTTP redirect test in ci/webcheck.sh
$pu = ci_pwd_user($db, $puid);
if (ci_pwd_set($pu, $user, 'Ci-Pwd-Web-Start-2026') <= 0) {
	ci_fail('admin setPassword for web test failed: '.$pu->error);
}
$st = pwdexpiry_state($db, ci_pwd_user($db, $puid));
if (!$st['must']) {
	ci_fail('cipwd not flagged before web test');
}
$admst = pwdexpiry_state($db, $user);
if ($admst['must']) {
	ci_fail('admin is flagged, web checks would be redirected');
}
ci_ok('cipwd ready for the web redirect test');

if (count($GLOBALS['ci_problems'])) {
	ci_fail(count($GLOBALS['ci_problems']).' PHP notices/warnings raised inside the modules');
}
echo "ALL CLI CHECKS PASSED\n";
exit(0);
