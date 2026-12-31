<?php
require __DIR__.'/../../app/Services/Deployment/ProjectRules.php';
use App\Services\Deployment\ProjectRules as Rules;

$cases = [
    'normal checkout' => Rules::validRelative('digitofina/apps/web'),
    'traversal blocked' => !Rules::validRelative('../private'),
    'nested traversal blocked' => !Rules::validRelative('demo/../private'),
    'absolute path blocked' => !Rules::validRelative('/etc'),
    'shell characters blocked' => !Rules::validRelative('demo;whoami'),
    'HTTPS canonicalized' => Rules::githubRepository('https://github.com/DigitoMove/digitofina-web.git') === 'digitomove/digitofina-web',
    'SSH canonicalized' => Rules::githubRepository('git@github.com:DigitoMove/digitofina-web.git') === 'digitomove/digitofina-web',
    'credentialed HTTPS strips user info' => Rules::githubRepository('https://fixture-token@github.com/DigitoMove/demo.git') === 'digitomove/demo',
    'credentialed HTTPS strips username and password' => Rules::githubRepository('https://fixture-user:fixture-password@github.com/DigitoMove/demo.git') === 'digitomove/demo',
    'encoded user info stripped' => Rules::githubRepository('https://fixture%40example.test:fixture-password@github.com/DigitoMove/demo.git') === 'digitomove/demo',
    'credentialed foreign host rejected' => Rules::githubRepository('https://fixture-user:fixture-password@github.com.evil.example/DigitoMove/demo.git') === null,
    'deceptive github username rejected' => Rules::githubRepository('https://github.com@evil.example/DigitoMove/demo.git') === null,
    'extra userinfo separator rejected' => Rules::githubRepository('https://fixture@evil.example@github.com/DigitoMove/demo.git') === null,
    'query rejected' => Rules::githubRepository('https://fixture@github.com/DigitoMove/demo.git?token=example') === null,
    'foreign remote rejected' => Rules::githubRepository('https://github.com.evil.example/DigitoMove/demo.git') === null,
    'file remote rejected' => Rules::githubRepository('file:///tmp/demo') === null,
    'sha exact' => Rules::validSha(str_repeat('a', 40)),
    'short sha rejected' => !Rules::validSha('abcdef'),
    'option-like branch rejected' => !Rules::validBranch('--force'),
    'traversal branch rejected' => !Rules::validBranch('feature/../main'),
    'ordinary branch accepted' => Rules::validBranch('release/v1.1'),
    'default deployment excludes migrations' => !in_array('migrate', Rules::plan('deploy'), true),
    'migration has backup gate' => Rules::migrates('deploy_migrate'),
    'migration workflow includes explicit migration' => Rules::plan('deploy_migrate') === ['pull','composer','clear','migrate','optimize'],
];
try { Rules::plan('migrate:fresh'); $cases['destructive action blocked'] = false; }
catch (RuntimeException $e) { $cases['destructive action blocked'] = true; }
$root = sys_get_temp_dir().'/deployment-rules-'.uniqid();
mkdir($root); mkdir($root.'/approved');
try {
    $cases['approved path canonical'] = Rules::resolve($root, 'approved') === $root.'/approved';
    try { Rules::resolve($root,'../'); $cases['resolve traversal blocked'] = false; }
    catch (RuntimeException $e) { $cases['resolve traversal blocked'] = true; }
    if (@symlink($root.'/approved', $root.'/link')) {
        try { Rules::resolve($root,'link'); $cases['symlink rejected'] = false; }
        catch (RuntimeException $e) { $cases['symlink rejected'] = true; }
        unlink($root.'/link');
    }
} finally { rmdir($root.'/approved'); rmdir($root); }
foreach ($cases as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ').$name.PHP_EOL;
}
exit(in_array(false, $cases, true) ? 1 : 0);
