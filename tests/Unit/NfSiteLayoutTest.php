<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/class.nfSiteLayout.php';

/** Estructura de un sitio multisitio: ligas, AGENTS.md / CLAUDE.md para agentes de IA y .gitignore. */
class NfSiteLayoutTest extends TestCase
{
    private string $tmp;
    private string $fw;
    private string $site;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/nfsite-' . bin2hex(random_bytes(4));
        $this->fw = $this->tmp . '/fw';
        $this->site = $this->tmp . '/site';
        mkdir($this->fw . '/admin', 0777, true);
        mkdir($this->fw . '/nframework', 0777, true);
        mkdir($this->fw . '/docs', 0777, true);
        mkdir($this->fw . '/img', 0777, true);
        mkdir($this->site, 0777, true);
        foreach (['router.php', 'img/bg-1.jpg', 'img/bg-2.jpg', 'AGENTS.md', 'llms.txt', 'docs/components.json'] as $f) {
            file_put_contents($this->fw . '/' . $f, 'x');
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function testLinksReportMissingOkAndSiteFiles(): void
    {
        symlink($this->fw . '/admin', $this->site . '/admin');
        mkdir($this->site . '/img');
        file_put_contents($this->site . '/img/bg-1.jpg', 'propio');
        $byPath = array_column(\nfSiteLayout::checkLinks($this->site, $this->fw), 'status', 'path');
        $this->assertSame('ok', $byPath['admin']);
        $this->assertSame('file', $byPath['img/bg-1.jpg']);
        $this->assertSame('missing', $byPath['nframework']);
        $this->assertArrayNotHasKey('docs', $byPath, 'docs/ solo se revisa en desarrollo');
    }

    public function testInstallAgentsCreatesFilesThatPointToTheFramework(): void
    {
        $before = array_column(\nfSiteLayout::checkAgents($this->site, $this->fw), 'status', 'file');
        $this->assertSame('missing', $before[$this->site . '/AGENTS.md']);

        $res = \nfSiteLayout::installAgents($this->site, $this->fw);
        $this->assertCount(2, $res['created']);
        $this->assertStringContainsString(realpath($this->fw) . '/AGENTS.md', file_get_contents($this->site . '/AGENTS.md'));
        $this->assertStringContainsString('@' . realpath($this->fw) . '/AGENTS.md', file_get_contents($this->site . '/CLAUDE.md'));

        $after = \nfSiteLayout::checkAgents($this->site, $this->fw);
        $this->assertSame(['ok'], array_values(array_unique(array_column($after, 'status'))));

        // Nunca sobrescribe lo que el sitio ya tiene.
        file_put_contents($this->site . '/AGENTS.md', "propio\n");
        \nfSiteLayout::installAgents($this->site, $this->fw);
        $this->assertSame("propio\n", file_get_contents($this->site . '/AGENTS.md'));
    }

    public function testAgentsWithoutReferenceOrWithStalePathAreReported(): void
    {
        file_put_contents($this->site . '/AGENTS.md', "Lea /opt/otro-framework/AGENTS.md\n");
        file_put_contents($this->site . '/CLAUDE.md', "# solo texto\n");
        $st = array_column(\nfSiteLayout::checkAgents($this->site, $this->fw), 'status', 'file');
        $this->assertSame('stale', $st[$this->site . '/AGENTS.md']);
        $this->assertSame('noref', $st[$this->site . '/CLAUDE.md']);

        // CLAUDE.md que solo importa el AGENTS.md del sitio es válido.
        file_put_contents($this->site . '/CLAUDE.md', "@AGENTS.md\n");
        $st = array_column(\nfSiteLayout::checkAgents($this->site, $this->fw), 'status', 'file');
        $this->assertSame('ok', $st[$this->site . '/CLAUDE.md']);
    }

    public function testSingleSiteOnlyChecksFrameworkSources(): void
    {
        $res = \nfSiteLayout::installAgents($this->fw, $this->fw);
        $this->assertSame([], $res['created']);
        $files = array_column(\nfSiteLayout::checkAgents($this->fw, $this->fw), 'file');
        $this->assertCount(count(\nfSiteLayout::AGENT_SOURCES), $files);

        unlink($this->fw . '/llms.txt');
        $st = array_column(\nfSiteLayout::checkAgents($this->fw, $this->fw), 'status', 'file');
        $this->assertSame('unreadable', $st[realpath($this->fw) . '/llms.txt']);
    }

    public function testGitignoreIsCreatedAndCompleted(): void
    {
        $this->assertNull(\nfSiteLayout::missingGitignore($this->site));
        file_put_contents($this->site . '/.gitignore', "admin/\nnframework\n/router.php");
        $missing = \nfSiteLayout::missingGitignore($this->site);
        $this->assertContains('/admin', $missing, 'admin/ no excluye una liga simbólica');
        $this->assertNotContains('/nframework', $missing);
        $this->assertNotContains('/router.php', $missing);

        $added = \nfSiteLayout::writeGitignore($this->site);
        $this->assertSame($missing, $added);
        $this->assertSame([], \nfSiteLayout::missingGitignore($this->site));
        $this->assertStringStartsWith("admin/\nnframework\n/router.php\n#", file_get_contents($this->site . '/.gitignore'));
        $this->assertSame([], \nfSiteLayout::writeGitignore($this->site), 'idempotente');
    }

    public function testGitRootFindsTheNearestRepository(): void
    {
        $this->assertNull(\nfSiteLayout::gitRoot($this->site));
        mkdir($this->site . '/.git');
        mkdir($this->site . '/sub');
        $this->assertSame(realpath($this->site), \nfSiteLayout::gitRoot($this->site . '/sub'));
    }

    public function testReferencedFrameworks(): void
    {
        $text = "@/opt/nframework/AGENTS.md\nlea `/var/www/fw/AGENTS.md` y @AGENTS.md";
        $this->assertSame(['/opt/nframework', '/var/www/fw'], \nfSiteLayout::referencedFrameworks($text));
    }
}
