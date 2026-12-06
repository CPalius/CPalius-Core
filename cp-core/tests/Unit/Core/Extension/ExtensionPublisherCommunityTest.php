<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Extension;

use App\Core\Extension\ExtensionCatalogue;
use App\Core\Extension\ExtensionPublisher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExtensionPublisher::class)]
final class ExtensionPublisherCommunityTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/cp-publisher-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path.'/'.$entry);
                }
            }
            @rmdir($path);

            return;
        }

        @unlink($path);
    }

    /**
     * @return array{name: string, version: string, file: string, sha256: string, size: int, manifest: array<string, mixed>, screenshot: null}
     */
    private function package(string $name, string $version = '1.0.0'): array
    {
        return [
            'name' => $name,
            'version' => $version,
            'file' => 'modules/'.$name.'/'.$name.'-'.$version.'.zip',
            'sha256' => str_repeat('a', 64),
            'size' => 100,
            'manifest' => ['core_version' => '>=2.2 <3'],
            'screenshot' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function index(): array
    {
        return json_decode((string) file_get_contents($this->dir.'/index.json'), true);
    }

    public function testACommunityListingCarriesItsProvenance(): void
    {
        $publisher = new ExtensionPublisher();
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), [
            'source' => 'community',
            'publisher' => 'u42',
            'author' => '  <b>Ada</b> ',
            'author_url' => 'https://ada.example/',
            'listing_url' => 'https://www.cpalius.com/tr/showcase/gallery',
        ]);

        $entry = $this->index()['modules']['Gallery'];

        self::assertSame('community', $entry['source']);
        self::assertSame('u42', $entry['publisher']);
        self::assertSame('Ada', $entry['author']);
        self::assertSame('https://ada.example/', $entry['author_url']);
        self::assertSame('https://www.cpalius.com/tr/showcase/gallery', $entry['listing_url']);
    }

    public function testNonHttpsLinksAreDropped(): void
    {
        (new ExtensionPublisher())->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), [
            'source' => 'community',
            'publisher' => 'u42',
            'author_url' => 'javascript:alert(1)',
            'listing_url' => 'http://plain.example/',
        ]);

        $entry = $this->index()['modules']['Gallery'];

        self::assertSame('', $entry['author_url']);
        self::assertSame('', $entry['listing_url']);
    }

    public function testACommunityListingNeedsAPublisherId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ExtensionPublisher())->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), ['source' => 'community']);
    }

    public function testACommunityListingCannotTakeAProjectName(): void
    {
        $publisher = new ExtensionPublisher();
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Blog'), ['source' => 'official']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('belongs to the project');

        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Blog', '9.9.9'), ['source' => 'community', 'publisher' => 'u42']);
    }

    public function testAnIndexEntryWrittenBeforeProvenanceExistedCountsAsOfficial(): void
    {
        // Every entry the project signed before this feature has no "source" key at all.
        file_put_contents($this->dir.'/index.json', json_encode([
            'schema' => 1,
            'serial' => 3,
            'modules' => ['Forum' => ['versions' => ['1.0.0' => ['zip' => 'modules/Forum/Forum-1.0.0.zip']], 'latest' => '1.0.0', 'free' => true]],
            'themes' => [],
        ]));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('belongs to the project');

        (new ExtensionPublisher())->addToIndex($this->dir.'/index.json', 'modules', $this->package('Forum', '9.0.0'), ['source' => 'community', 'publisher' => 'u42']);
    }

    public function testAnotherAuthorCannotUpdateAListing(): void
    {
        $publisher = new ExtensionPublisher();
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), ['source' => 'community', 'publisher' => 'u42']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('another author');

        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery', '1.0.1'), ['source' => 'community', 'publisher' => 'u99']);
    }

    public function testTheSameAuthorCanPublishAnUpdate(): void
    {
        $publisher = new ExtensionPublisher();
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), ['source' => 'community', 'publisher' => 'u42']);
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery', '1.1.0'), ['source' => 'community', 'publisher' => 'u42']);

        self::assertSame('1.1.0', $this->index()['modules']['Gallery']['latest']);
    }

    public function testAnUpdateThatForgetsTheAuthorIsRefusedNotSilentlyOfficial(): void
    {
        $publisher = new ExtensionPublisher();
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), ['source' => 'community', 'publisher' => 'u42', 'author' => 'Ada']);

        // A later run that only restates the text must neither lose the owner nor turn the listing official.
        $this->expectException(\InvalidArgumentException::class);
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery', '1.0.1'), ['title' => 'Gallery']);
    }

    public function testOnlyTheNewestFiveVersionsStayInTheIndex(): void
    {
        $publisher = new ExtensionPublisher();

        foreach (['1.0.0', '1.1.0', '1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.6.0'] as $version) {
            $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery', $version), ['source' => 'community', 'publisher' => 'u42']);
        }

        $versions = array_keys($this->index()['modules']['Gallery']['versions']);
        sort($versions, \SORT_NATURAL);

        self::assertSame(['1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.6.0'], $versions);
        self::assertSame('1.6.0', $this->index()['modules']['Gallery']['latest']);
    }

    public function testWithdrawingMarksTheListingAndTheCatalogueReadsIt(): void
    {
        $publisher = new ExtensionPublisher();
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), ['source' => 'community', 'publisher' => 'u42']);
        $publisher->withdraw($this->dir.'/index.json', 'modules', 'Gallery', '  <i>Leaks data</i>  ');

        $entry = $this->index()['modules']['Gallery'];

        self::assertSame('Leaks data', $entry['withdrawn']['reason']);
        self::assertSame('Leaks data', ExtensionCatalogue::withdrawal($entry)['reason']);
        self::assertNull(ExtensionCatalogue::withdrawal(['title' => 'x']));
    }

    public function testPublishingAgainWithTheFlagClearedReinstatesAListing(): void
    {
        $publisher = new ExtensionPublisher();
        $meta = ['source' => 'community', 'publisher' => 'u42'];
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery'), $meta);
        $publisher->withdraw($this->dir.'/index.json', 'modules', 'Gallery', 'Bug');
        $publisher->addToIndex($this->dir.'/index.json', 'modules', $this->package('Gallery', '1.0.1'), $meta + ['withdrawn' => false]);

        self::assertArrayNotHasKey('withdrawn', $this->index()['modules']['Gallery']);
    }

    public function testAnArchiveIsRebuiltDeterministically(): void
    {
        $source = $this->dir.'/upload.zip';
        $zip = new \ZipArchive();
        $zip->open($source, \ZipArchive::CREATE);
        $zip->addFromString('Gallery/module.json', '{"version":"1.2.3"}');
        $zip->addFromString('Gallery/Tests/SkipMeTest.php', '<?php');
        $zip->addFromString('Gallery/src.txt', 'hello');
        $zip->close();

        $publisher = new ExtensionPublisher();
        $first = $publisher->buildPackageFromArchive('modules', $source, $this->dir.'/out1', 'Gallery');
        sleep(1);
        $second = $publisher->buildPackageFromArchive('modules', $source, $this->dir.'/out2', 'Gallery');

        self::assertSame('1.2.3', $first['version']);
        self::assertSame($first['sha256'], $second['sha256']);

        $built = new \ZipArchive();
        $built->open($this->dir.'/out1/'.$first['file']);
        self::assertNotFalse($built->locateName('Gallery/src.txt'));
        self::assertFalse($built->locateName('Gallery/Tests/SkipMeTest.php'));
    }

    public function testAnArchiveWithTheWrongFolderIsRefused(): void
    {
        $source = $this->dir.'/upload.zip';
        $zip = new \ZipArchive();
        $zip->open($source, \ZipArchive::CREATE);
        $zip->addFromString('Other/module.json', '{"version":"1.2.3"}');
        $zip->close();

        $this->expectException(\InvalidArgumentException::class);

        (new ExtensionPublisher())->buildPackageFromArchive('modules', $source, $this->dir.'/out', 'Gallery');
    }
}
