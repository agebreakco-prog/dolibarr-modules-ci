# dolibarr-modules-ci

CI for two GPL v3 Dolibarr modules by Pajaron OÜ: **MarginGuard** and **PropalExpire**.

- `lint`: `php -l` on every PHP file with PHP 7.4 and 8.1.
- `install`: Dolibarr 20 + MariaDB in Docker, modules copied to `htdocs/custom`, enabled,
  MarginGuard trigger checked, PropalExpire cron run (dry run, then real), setup pages opened.
  Fails on any PHP fatal/warning/notice/deprecation coming from the modules.

Module sources: the release zips `module_<name>-1.0.0.zip` (or `<name>/` folders).
