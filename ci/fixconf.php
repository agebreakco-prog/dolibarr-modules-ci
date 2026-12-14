<?php
// Make sure conf.php declares the custom/ alternative root (needed for external modules).
$f = '/var/www/html/conf/conf.php';
$c = file_get_contents($f);
if (preg_match('/^\s*\$dolibarr_main_document_root_alt\s*=/m', $c)) {
	echo "conf.php already has document_root_alt\n";
	exit(0);
}
$c = preg_replace('/\?>\s*$/', '', $c);
$c .= "\n\$dolibarr_main_url_root_alt='/custom';\n\$dolibarr_main_document_root_alt='/var/www/html/custom';\n";
if (file_put_contents($f, $c) === false) {
	fwrite(STDERR, "Cannot write $f\n");
	exit(1);
}
echo "Added document_root_alt to conf.php\n";
