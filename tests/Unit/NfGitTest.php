<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/class.nfGit.php';

/** Git de Admin → Actualizar: estado, validaciones, credenciales y commit de archivos seleccionados. */
class NfGitTest extends TestCase
{
    public function testParseStatusHandlesRenamesAndSpaces(): void
    {
        $z = " M a.php\0?? dir con espacio/\0R  nuevo.php\0viejo.php\0D  borrado.php\0";
        $files = \nfGit::parseStatus($z);
        $this->assertSame([
            ['code' => ' M', 'path' => 'a.php', 'orig' => null],
            ['code' => '??', 'path' => 'dir con espacio/', 'orig' => null],
            ['code' => 'R ', 'path' => 'nuevo.php', 'orig' => 'viejo.php'],
            ['code' => 'D ', 'path' => 'borrado.php', 'orig' => null],
        ], $files);
    }

    public function testValidations(): void
    {
        $this->assertTrue(\nfGit::validRemoteUrl('https://github.com/nlared/nframework.git'));
        $this->assertTrue(\nfGit::validRemoteUrl('git@github.com:nlared/sitio.git'));
        $this->assertFalse(\nfGit::validRemoteUrl('ext::sh -c touch% /tmp/x'));
        $this->assertFalse(\nfGit::validRemoteUrl('--upload-pack=x'));
        $this->assertFalse(\nfGit::validBranch('-f'));
        $this->assertFalse(\nfGit::validBranch('a..b'));
        $this->assertNull(\nfGit::authorError('Ana', 'ana@ejemplo.com'));
        $this->assertNotNull(\nfGit::authorError("Ana\nX", 'ana@ejemplo.com'));
        $this->assertNotNull(\nfGit::authorError('Ana', 'no-es-correo'));
        $this->assertFalse(\nfGit::hasCredentials(['user' => 'a', 'pass' => '']));
        $this->assertFalse(\nfGit::hasCredentials(['user' => ['x'], 'pass' => 'y']));
        $this->assertTrue(\nfGit::hasCredentials(['user' => 'a', 'pass' => 'b']));
    }

    public function testAuthErrorsAreDetected(): void
    {
        $this->assertTrue(\nfGit::isAuthError("fatal: could not read Username for 'https://github.com': terminal prompts disabled"));
        $this->assertTrue(\nfGit::isAuthError("remote: Permission to nlared/nframework.git denied to x.\nfatal: unable to access"));
        $this->assertTrue(\nfGit::isAuthError('git@github.com: Permission denied (publickey).'));
        $this->assertFalse(\nfGit::isAuthError('Everything up-to-date'));
    }

    public function testCredentialsGoThroughAskpassEnvironment(): void
    {
        $home = sys_get_temp_dir() . '/nfgit-home-' . bin2hex(random_bytes(4));
        mkdir($home);
        $git = new \nfGit('/tmp/repo', $home);
        $env = $git->env(['user' => 'ana', 'pass' => 's3cr3t']);
        $this->assertSame('s3cr3t', $env['NF_GIT_PASS']);
        $this->assertStringNotContainsString('s3cr3t', (string) file_get_contents($env['GIT_ASKPASS']), 'el script no guarda secretos');
        $keys = [];
        for ($i = 0; $i < (int) $env['GIT_CONFIG_COUNT']; $i++) {
            $keys[] = [$env['GIT_CONFIG_KEY_' . $i], $env['GIT_CONFIG_VALUE_' . $i]];
        }
        $this->assertSame(['safe.directory', '/tmp/repo'], $keys[0]);
        // Ninguna variable vacía: proc_open las descarta y git fallaría con "missing config value".
        $this->assertNotContains('', $env);
        $this->assertSame(['-c', 'credential.helper='], \nfGit::credentialArgs(['user' => 'ana', 'pass' => 's3cr3t']));
        $this->assertSame([], \nfGit::credentialArgs(null));
        $this->assertArrayNotHasKey('NF_GIT_PASS', $git->env());

        // El script responde usuario y contraseña según el prompt de git.
        $user = shell_exec('NF_GIT_USER=ana NF_GIT_PASS=s3cr3t ' . escapeshellarg($env['GIT_ASKPASS']) . " 'Username for x'");
        $pass = shell_exec('NF_GIT_USER=ana NF_GIT_PASS=s3cr3t ' . escapeshellarg($env['GIT_ASKPASS']) . " 'Password for x'");
        $this->assertSame("ana\n", $user);
        $this->assertSame("s3cr3t\n", $pass);
        exec('rm -rf ' . escapeshellarg($home));
    }

    public function testGitRunsWithCredentials(): void
    {
        if (trim((string) shell_exec('command -v git')) === '') {
            $this->markTestSkipped('git no está instalado');
        }
        $dir = sys_get_temp_dir() . '/nfgit-cred-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $git = new \nfGit($dir, sys_get_temp_dir());
        $git->run(['init', '-q']);
        // Antes fallaba con "missing config value GIT_CONFIG_VALUE_1" en cuanto había credenciales.
        $r = $git->run(['config', '--get-all', 'credential.helper'], ['user' => 'ana', 'pass' => 's3cr3t']);
        $this->assertSame(0, $r['code'], $r['output']);
        $this->assertSame('', $r['output']);

        // Un remoto SSH de GitHub va por HTTPS solo cuando hay token; origin no cambia.
        foreach (['git@github.com:a/b.git', 'ssh://git@github.com/a/b.git'] as $url) {
            $this->assertSame('https://github.com/a/b.git', $git->run(['ls-remote', '--get-url', $url], ['user' => 'ana', 'pass' => 's3cr3t'])['output']);
            $this->assertSame($url, $git->run(['ls-remote', '--get-url', $url])['output']);
        }
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testCommitOnlySelectedChangedFiles(): void
    {
        if (trim((string) shell_exec('command -v git')) === '') {
            $this->markTestSkipped('git no está instalado');
        }
        $dir = sys_get_temp_dir() . '/nfgit-repo-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $git = new \nfGit($dir, sys_get_temp_dir());
        $git->run(['init', '-q']);
        file_put_contents($dir . '/a.txt', "a\n");
        file_put_contents($dir . '/b.txt', "b\n");

        $r = $git->commit(['a.txt', '../fuera.txt'], 'feat: a', 'Ana', 'ana@ejemplo.com');
        $this->assertSame(0, $r['code'], $r['output']);
        $this->assertSame("a.txt\n", (string) shell_exec('git -C ' . escapeshellarg($dir) . ' -c safe.directory=* show --name-only --pretty=format: HEAD'));
        $this->assertSame([['code' => '??', 'path' => 'b.txt', 'orig' => null]], $git->status()['files']);
        $this->assertSame('Ana <ana@ejemplo.com>', trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' -c safe.directory=* log -1 --pretty=%an\ \<%ae\>')));

        $this->assertSame(1, $git->commit(['no-existe.txt'], 'x', 'Ana', 'ana@ejemplo.com')['code']);
        $this->assertSame(1, $git->commit(['b.txt'], '   ', 'Ana', 'ana@ejemplo.com')['code']);
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testPushToCurrentOrOtherBranch(): void
    {
        if (trim((string) shell_exec('command -v git')) === '') {
            $this->markTestSkipped('git no está instalado');
        }
        $base = sys_get_temp_dir() . '/nfgit-push-' . bin2hex(random_bytes(4));
        mkdir($base . '/copia', 0700, true);
        $remote = new \nfGit($base, sys_get_temp_dir());
        $remote->run(['init', '-q', '--bare', $base . '/remoto.git']);
        $git = new \nfGit($base . '/copia', sys_get_temp_dir());
        $git->run(['init', '-q', '-b', 'main']);
        $git->run(['remote', 'add', 'origin', $base . '/remoto.git']);
        $commit = function (string $text) use ($git, $base): string {
            file_put_contents($base . '/copia/a.txt', $text);
            $this->assertSame(0, $git->commit(['a.txt'], 'feat: ' . $text, 'Ana', 'ana@ejemplo.com')['code']);
            return $git->run(['rev-parse', 'HEAD'])['output'];
        };
        $at = fn (string $branch) => $git->run(['ls-remote', 'origin', 'refs/heads/' . $branch])['output'];

        // Otra rama antes que la actual: se crea sin convertirse en el upstream.
        $one = $commit('uno');
        $r = $git->push(null, 'propuesta/uno');
        $this->assertSame(0, $r['code'], $r['output']);
        $this->assertStringStartsWith($one, $at('propuesta/uno'));
        $this->assertSame('', $git->status()['upstream']);

        $this->assertSame(0, $git->push()['code']);
        $this->assertSame('origin/main', $git->status()['upstream']);

        $two = $commit('dos');
        $this->assertSame(0, $git->push(null, 'propuesta/dos')['code']);
        $this->assertStringStartsWith($two, $at('propuesta/dos'));
        $this->assertStringStartsWith($one, $at('main'), 'la rama actual del remoto no cambia');
        $this->assertSame('main', $git->status()['branch']);
        $this->assertSame(['main', 'propuesta/dos', 'propuesta/uno'], $git->remoteBranches());

        // Nunca fuerza: una rama remota con otros commits se rechaza y queda igual.
        $git->run(['reset', '-q', '--hard', $one]);
        $commit('tres');
        $r = $git->push(null, 'propuesta/dos');
        $this->assertNotSame(0, $r['code']);
        $this->assertStringContainsString('use otro nombre de rama', $r['output']);
        $this->assertStringStartsWith($two, $at('propuesta/dos'));

        foreach (['-f', '+main', 'a:b', 'a..b', 'HEAD', 'x.lock', 'a b', 'fin/'] as $bad) {
            $this->assertSame('Nombre de rama inválido.', $git->push(null, $bad)['output'], $bad);
        }
        exec('rm -rf ' . escapeshellarg($base));
    }
}
