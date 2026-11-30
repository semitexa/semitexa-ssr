<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Application\Job;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Scheduler\Attribute\AsScheduledJob;
use Semitexa\Ssr\Application\Job\Sitemap\SitemapRegenerationJob;

/**
 * ssr's scheduled jobs live under Application/Job/. ai:verify's job placement
 * rule (module_structure.job_wrong_location) keeps them there: it reads what
 * each class declares, aliases and qualified names included, which a text
 * scan here could not (review, ssr#204). This test holds what the move must
 * not change. The schedule row is found by its key, and the scheduler
 * rewrites the class in that row on its next sync.
 */
// verify:accept-test-change the placement scan (SsrJobsLiveInTheJobFolderTest) duplicated ai:verify's job_wrong_location with a weaker parser that missed aliases; cut under the two-round rule (review, ssr#204)
final class SitemapJobKeepsItsScheduleKeyTest extends TestCase
{
    #[Test]
    public function the_sitemap_job_keeps_its_schedule_key_after_the_move(): void
    {
        $attributes = (new \ReflectionClass(SitemapRegenerationJob::class))->getAttributes(AsScheduledJob::class);

        self::assertCount(1, $attributes);
        self::assertSame('ssr.sitemap_regeneration', $attributes[0]->newInstance()->key);
    }
}
