<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services;

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemVersion;
use App\Modules\Problems\Services\Package\Package;
use App\Modules\Problems\Services\Package\PackageFormat;
use Closure;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use ZipArchive;

/**
 * The original demo problems (database/demo/problems/<slug>/). Each directory is a package without its tests;
 * tests.php generates them with a seeded generator and a reference answer. Installation goes through the same
 * {@see PackageFormat} and {@see Authoring::import()} as an uploaded zip.
 */
final class DemoProblems
{
    public function __construct(private readonly PackageFormat $format, private readonly Authoring $authoring) {}

    public static function directory(): string
    {
        return database_path('demo/problems');
    }

    /** @return list<string> */
    public function slugs(): array
    {
        $dirs = glob(self::directory().'/*', GLOB_ONLYDIR) ?: [];
        sort($dirs);

        return array_map(basename(...), $dirs);
    }

    /** @return array<string, string> path → bytes, tests included */
    public function files(string $slug): array
    {
        $dir = self::directory().'/'.$slug;
        $files = [];
        foreach ((new Finder)->files()->in($dir)->notName('tests.php')->sortByName() as $f) {
            $files[str_replace('\\', '/', $f->getRelativePathname())] = $f->getContents();
        }
        /** @var Closure(Randomizer): list<array{string, string}> $generate */
        $generate = require $dir.'/tests.php';
        foreach ($generate(new Randomizer(new Mt19937(crc32($slug)))) as $i => [$input, $answer]) {
            $name = sprintf('tests/%02d', $i + 1);
            $files["{$name}.in"] = $input;
            $files["{$name}.ans"] = $answer;
        }

        return $files;
    }

    public function package(string $slug): Package
    {
        $package = $this->format->parse($this->files($slug));
        if ($package->slug !== $slug) {
            throw new RuntimeException("demo package {$slug} declares slug {$package->slug}");
        }

        return $package;
    }

    /**
     * Installs every demo problem whose content differs from its published version, as a new published version
     * (without a package check: `tarazy:demo-check` runs one). Returns slug → what happened.
     *
     * @param  list<string>  $only  slugs to install (empty: all)
     * @return array<string, 'installed'|'unchanged'>
     */
    public function install(array $only = []): array
    {
        $done = [];
        foreach ($this->slugs() as $slug) {
            if ($only !== [] && ! in_array($slug, $only, true)) {
                continue;
            }
            $package = $this->package($slug);
            $problem = Problem::query()->with('publishedVersion')->where('slug', $slug)->first();
            $current = $problem?->publishedVersion;
            if ($current !== null && $this->same($current, $package) && $problem->draft()->doesntExist()) {
                $problem->update(['topics' => $package->topics, 'difficulty' => $package->difficulty]);
                $done[$slug] = 'unchanged';

                continue;
            }
            $version = $this->authoring->import($package, null, null, 'demo');
            $this->authoring->publishUnchecked($version, 'demo data');
            $done[$slug] = 'installed';
        }

        return $done;
    }

    /** Writes every demo package as <dir>/<slug>.zip (for manual import and the browser tests). */
    public function export(string $dir): void
    {
        foreach ($this->slugs() as $slug) {
            $zip = new ZipArchive;
            if ($zip->open("{$dir}/{$slug}.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("cannot write {$dir}/{$slug}.zip");
            }
            foreach ($this->files($slug) as $name => $bytes) {
                $zip->addFromString($name, $bytes);
            }
            $zip->close();
        }
    }

    private function same(ProblemVersion $v, Package $p): bool
    {
        return $v->title === $p->title && $v->statement_md === $p->statement
            && $this->authoring->fingerprint($v) === $this->authoring->packageFingerprint($p);
    }
}
