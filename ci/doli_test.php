<?php
/*
 * CLI install test for MarginGuard + PropalExpire on a fresh Dolibarr.
 * Enables the modules, checks the MarginGuard trigger blocks a below-cost proposal for a
 * non-admin user, then runs the PropalExpire cron method (dry run, then real close).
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
foreach (array('modSociete', 'modProduct', 'modPropale', 'modCommande', 'modFacture', 'modMargin', 'modCron', 'modMarginGuard', 'modPropalExpire') as $mod) {
	$res = activateModule($mod);
	if (!empty($res['errors'])) {
		ci_fail("activateModule($mod): ".implode(' | ', (array) $res['errors']));
	}
	ci_ok("enabled $mod");
	// Reload constants like a new HTTP request would (activateModule skips deps only if their const is loaded)
	$conf->setValues($db);
}
$conf->setValues($db);
foreach (array('marginguard', 'propalexpire') as $m) {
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

if (count($GLOBALS['ci_problems'])) {
	ci_fail(count($GLOBALS['ci_problems']).' PHP notices/warnings raised inside the modules');
}
echo "ALL CLI CHECKS PASSED\n";
exit(0);
