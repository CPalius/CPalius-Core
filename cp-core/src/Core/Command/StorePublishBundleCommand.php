<?php

declare(strict_types=1);

namespace App\Core\Command;

use App\Core\Extension\ExtensionCatalogue;
use App\Core\Extension\ExtensionPublisher;
use App\Core\Extension\PackageInspector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Publisher side of the community store, run on the machine that holds the signing key.
 *
 * It takes the bundle the showcase exported and trusts none of it: every ZIP is hashed against the bundle,
 * inspected again with the same rules as at upload, checked for name ownership against the index it is about to
 * sign, and only then rebuilt, recorded and signed. The showcase is a proposal; this command is the decision.
 *
 * The index is edited in a copy and replaced only when the run is allowed to finish, so an aborted run never leaves
 * a half-edited index behind. Nothing is uploaded here; yayinla-eklenti.sh does that, last.
 */
#[AsCommand(
    name: 'cp:store:publish-bundle',
    description: 'Signing machine: re-checks a community bundle, adds it to the extension index and signs the index.',
)]
final class StorePublishBundleCommand extends Command
{
    private const MAX_TITLE = 80;
    private const MAX_SUMMARY = 300;

    public function __construct(
        private readonly PackageInspector $inspector,
        private readonly ExtensionCatalogue $catalogue,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $akis = $this->projectDir.'/CPalius-Gereklilikler/sunucu-akisi';

        $this
            ->addArgument('bundle', InputArgument::REQUIRED, 'The community-bundle ZIP downloaded from the showcase.')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Publishing tree (extensions/, modules/, themes/).', $akis)
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'Signing key file.', $this->projectDir.'/CPalius-Gereklilikler/.imza-anahtari')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Refuse to sign anything when any entry fails.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything, write and sign nothing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $fs = new Filesystem();
        $out = rtrim((string) $input->getOption('out'), '/\\');
        $indexPath = $out.'/extensions/index.json';
        $sigPath = $out.'/extensions/index.sig';
        $keyPath = (string) $input->getOption('key');
        $dry = (bool) $input->getOption('dry-run');

        if (!$dry && !is_file($keyPath)) {
            $io->error('Signing key not found: '.$keyPath);

            return Command::FAILURE;
        }

        $bundle = $this->readBundle((string) $input->getArgument('bundle'), $io);

        if ($bundle === null) {
            return Command::FAILURE;
        }

        [$zip, $data] = $bundle;
        $work = sys_get_temp_dir().'/cpalius-publish-'.bin2hex(random_bytes(6));
        $fs->mkdir($work);
        $workIndex = $work.'/index.json';

        if (is_file($indexPath)) {
            $fs->copy($indexPath, $workIndex);
        }

        $publisher = new ExtensionPublisher();
        $failures = [];
        $done = 0;

        try {
            foreach ($data['entries'] as $entry) {
                $label = (string) ($entry['type'] ?? '?').'/'.(string) ($entry['name'] ?? '?').' '.(string) ($entry['version'] ?? '?');

                try {
                    $this->publishEntry($zip, (array) $entry, $publisher, $workIndex, $out, $work);
                    ++$done;
                    $io->writeln('  <info>ok</info>   '.$label);
                } catch (\Throwable $e) {
                    $failures[] = $label.': '.$e->getMessage();
                    $io->writeln('  <error>FAIL</error> '.$label.' — '.$e->getMessage());
                }
            }

            foreach ($data['withdrawn'] as $w) {
                $label = 'withdraw '.(string) ($w['type'] ?? '?').'/'.(string) ($w['name'] ?? '?');

                try {
                    $publisher->withdraw($workIndex, (string) ($w['type'] ?? ''), (string) ($w['name'] ?? ''), (string) ($w['reason'] ?? ''));
                    ++$done;
                    $io->writeln('  <info>ok</info>   '.$label);
                } catch (\Throwable $e) {
                    // A listing that was never signed into the index needs no withdrawal; report it, do not stop.
                    $io->writeln('  <comment>skip</comment> '.$label.' — '.$e->getMessage());
                }
            }

            if ($failures !== [] && $input->getOption('strict')) {
                $io->error('Strict mode: '.\count($failures).' entry(ies) failed. Nothing was signed.');

                return Command::FAILURE;
            }

            if ($done === 0) {
                $io->warning('Nothing could be published.');

                return Command::FAILURE;
            }

            if ($dry) {
                $io->success($done.' item(s) would be published. Dry run: nothing written or signed.');

                return $failures === [] ? Command::SUCCESS : Command::FAILURE;
            }

            $fs->mkdir(\dirname($indexPath));
            $fs->copy($workIndex, $indexPath, true);
            $serial = $publisher->finalize($indexPath, $sigPath, $keyPath);
            $io->success(\sprintf('%d item(s) added, index signed (serial %d). Upload with: bash yayinla-eklenti.sh yukle', $done, $serial));

            return $failures === [] ? Command::SUCCESS : Command::FAILURE;
        } finally {
            $zip->close();
            $fs->remove($work);
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function publishEntry(\ZipArchive $bundle, array $entry, ExtensionPublisher $publisher, string $indexPath, string $out, string $work): void
    {
        $type = (string) ($entry['type'] ?? '');
        $name = (string) ($entry['name'] ?? '');
        $version = (string) ($entry['version'] ?? '');
        $file = (string) ($entry['file'] ?? '');
        $sha = strtolower((string) ($entry['sha256'] ?? ''));

        if (!\in_array($type, ['modules', 'themes'], true) || preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,39}$/', $name) !== 1 || preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
            throw new \InvalidArgumentException('The entry has an invalid type, name or version.');
        }

        if (preg_match('~^packages/[A-Za-z0-9._-]+\.zip$~', $file) !== 1 || preg_match('/^[a-f0-9]{64}$/', $sha) !== 1) {
            throw new \InvalidArgumentException('The entry has an invalid file path or checksum.');
        }

        $stream = $bundle->getStream($file);

        if ($stream === false) {
            throw new \RuntimeException('The package is missing from the bundle.');
        }

        $zipPath = $work.'/'.bin2hex(random_bytes(6)).'.zip';
        $target = fopen($zipPath, 'wb');

        if ($target === false) {
            throw new \RuntimeException('Cannot write a temporary file.');
        }

        stream_copy_to_stream($stream, $target, PackageInspector::MAX_BYTES + 1);
        fclose($target);
        fclose($stream);

        if (!hash_equals($sha, (string) hash_file('sha256', $zipPath))) {
            throw new \RuntimeException('The package does not match the checksum in the bundle.');
        }

        $inspection = $this->inspector->inspect($zipPath, $type, $this->reservedNames($type, $indexPath));

        if (!$inspection->ok()) {
            throw new \RuntimeException('Inspection failed: '.implode(' | ', \array_slice($inspection->errors, 0, 3)));
        }

        if ($inspection->name !== $name || $inspection->version !== $version) {
            throw new \RuntimeException('The package says it is '.$inspection->name.' '.$inspection->version.', the bundle says '.$name.' '.$version.'.');
        }

        $package = $publisher->buildPackageFromArchive($type, $zipPath, $out, $name);

        $features = array_values(array_filter(array_map(
            static fn (mixed $f): string => mb_substr(trim(strip_tags((string) $f)), 0, 100),
            \array_slice((array) ($entry['features'] ?? []), 0, 8),
        ), static fn (string $f): bool => $f !== ''));

        $stability = (string) ($entry['stability'] ?? 'stable');

        $publisher->addToIndex($indexPath, $type, $package, [
            'title' => mb_substr(trim(strip_tags((string) ($entry['title'] ?? $name))), 0, self::MAX_TITLE) ?: $name,
            'summary' => mb_substr(trim(strip_tags((string) ($entry['summary'] ?? ''))), 0, self::MAX_SUMMARY),
            'category' => 'community',
            'free' => true,
            'bundled' => false,
            'stability' => \in_array($stability, ['stable', 'beta'], true) ? $stability : 'stable',
            'features' => $features,
            'source' => 'community',
            'publisher' => (string) ($entry['publisher'] ?? ''),
            'author' => (string) ($entry['author'] ?? ''),
            'author_url' => (string) ($entry['author_url'] ?? ''),
            'listing_url' => (string) ($entry['listing_url'] ?? ''),
            // A release that a reviewer approved after a withdrawal puts the listing back on sale.
            'withdrawn' => false,
        ], mb_substr(trim(strip_tags((string) ($entry['notes'] ?? ''))), 0, 300));
    }

    /**
     * Names this run must not hand to a community author: the platform's, the project's own entries in the index,
     * and anything installed locally that the index does not already attribute to a community listing.
     *
     * @return list<string>
     */
    private function reservedNames(string $type, string $indexPath): array
    {
        $index = is_file($indexPath) ? json_decode((string) file_get_contents($indexPath), true) : null;
        $entries = \is_array($index) && \is_array($index[$type] ?? null) ? $index[$type] : [];
        $community = [];
        $names = PackageInspector::RESERVED_NAMES;

        foreach ($entries as $name => $entry) {
            if (\is_array($entry) && ($entry['source'] ?? 'official') === 'community') {
                $community[(string) $name] = true;
            } else {
                $names[] = (string) $name;
            }
        }

        foreach (array_keys($this->catalogue->installed($type)) as $name) {
            if (!isset($community[(string) $name])) {
                $names[] = (string) $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array{0: \ZipArchive, 1: array{entries: list<mixed>, withdrawn: list<mixed>}}|null
     */
    private function readBundle(string $path, SymfonyStyle $io): ?array
    {
        if (!is_file($path)) {
            $io->error('Bundle not found: '.$path);

            return null;
        }

        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            $io->error('The bundle is not a readable ZIP.');

            return null;
        }

        $json = $zip->getFromName('bundle.json');
        $data = \is_string($json) ? json_decode($json, true) : null;

        if (!\is_array($data) || (int) ($data['schema'] ?? 0) !== 1) {
            $zip->close();
            $io->error('bundle.json is missing or has an unknown schema.');

            return null;
        }

        return [$zip, ['entries' => array_values((array) ($data['entries'] ?? [])), 'withdrawn' => array_values((array) ($data['withdrawn'] ?? []))]];
    }
}
