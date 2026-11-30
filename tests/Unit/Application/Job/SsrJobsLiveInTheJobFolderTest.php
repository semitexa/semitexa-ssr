<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Application\Job;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Scheduler\Attribute\AsScheduledJob;
use Semitexa\Ssr\Application\Job\Sitemap\SitemapRegenerationJob;

/**
 * ssr's scheduled jobs live under Application/Job/, where ai:verify's job
 * placement rule expects them. The schedule row is found by its key, and the
 * scheduler rewrites the class in that row on its next sync, so the key is
 * what must not change when a job moves.
 */
final class SsrJobsLiveInTheJobFolderTest extends TestCase
{
    #[Test]
    public function the_sitemap_job_keeps_its_schedule_key_after_the_move(): void
    {
        $attributes = (new \ReflectionClass(SitemapRegenerationJob::class))->getAttributes(AsScheduledJob::class);

        self::assertCount(1, $attributes);
        self::assertSame('ssr.sitemap_regeneration', $attributes[0]->newInstance()->key);
    }

    #[Test]
    public function no_scheduled_job_of_ssr_lives_outside_application_job(): void
    {
        $src = dirname(__DIR__, 4) . '/src';
        $outside = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($src) + 1);
            if (str_starts_with($relative, 'Application/Job/')) {
                continue;
            }
            // A file this cannot read is a file it cannot vouch for, not a file with no job in it.
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source, "cannot read {$relative}");
            if (preg_match('/#\[AsScheduledJob\b|implements\s+[^{]*\bScheduledJobInterface\b/', self::code($source)) === 1) {
                $outside[] = $relative;
            }
        }

        self::assertSame([], $outside, 'a scheduled job outside Application/Job/');
    }

    /**
     * The file's code without its comments and strings: an attribute's usage
     * example in a nowdoc (PublishesScope's) is not a job.
     */
    private static function code(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        return $code;
    }
}
