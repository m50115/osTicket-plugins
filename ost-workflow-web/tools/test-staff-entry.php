<?php
// CI test (1.1): OstWorkflowWebPlugin::registerStaffEntry() against a simulated core Application (same shape as
// osTickets include/class.app.php: NON-static registerStaffApp, private static list). Run by ci-check.sh.
$src = $argv[1];
define('INCLUDE_DIR', '/nonexistent/');
class Plugin {}
class Signal { static function connect() {} }
class OstWorkflowWebConfig {}
$fail = function ($m) { fwrite(STDERR, "FAIL: $m\n"); exit(1); };
// source with the core requires neutralised (they only pull class.plugin.php / config.php)
$code = preg_replace('/^\s*require_once\(.*\);\s*$/m', '', file_get_contents($src . '/workflow-web.php'));
eval('?>' . $code);

// 1) (argv[2] unset) no Application class and no class.app.php: does nothing, no throw
if (OstWorkflowWebPlugin::registerStaffEntry() !== false) $fail('should be a no-op without Application');

// 2) simulated Application (declared conditionally so step 1 sees no class)
if (!empty($argv[2])) { class Application {
    private static $staff_apps = array();
    function registerStaffApp($desc, $href, $info = array()) { if ($desc === 'BOOM') throw new Exception('x'); self::$staff_apps[] = array_merge($info, array('desc' => $desc, 'href' => $href)); }
    static function getStaffApps() { return self::$staff_apps; }
} }
if (empty($argv[2])) { echo "ok (no Application)\n"; exit(0); }
foreach (array(array('/', '/workflow/'), array('/support/', '/support/workflow/'), array('/a/b', '/a/b/workflow/')) as $c) {
    if (OstWorkflowWebPlugin::registerStaffEntry($c[0]) !== true) $fail("not registered for root $c[0]");
    $apps = Application::getStaffApps(); $last = end($apps);
    if ($last['desc'] !== 'Workflow' || $last['href'] !== $c[1]) $fail("root $c[0] gave " . json_encode($last));
}
// 3) an app registered by someone else is preserved
if (count(Application::getStaffApps()) !== 3) $fail('entries not additive');

// 4) a throwing registry never propagates
if (OstWorkflowWebPlugin::registerStaffEntry('/', 'BOOM') !== false) $fail('throw not swallowed');
echo "ok\n";
