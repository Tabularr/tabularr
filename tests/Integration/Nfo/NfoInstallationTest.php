<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Nfo\Writing\NfoMark;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoWriteOptions;
use App\Nfo\Writing\NfoXml;
use Tests\Support\FixedInstallationId;
use Tests\Support\NfoWriterDatabaseTest;

/** Two installations on one share, such as a server and a desktop, leave each other's NFO files alone. */
final class NfoInstallationTest extends NfoWriterDatabaseTest
{
    private const string THEIRS = "<tvshow>\n  <title>Firefly</title>\n  <studio>Theirs</studio>\n</tvshow>\n";

    public function testAFileAnotherInstallationWroteIsSomebodyElses(): void
    {
        $this->sonarr();
        $theirs = NfoMark::marked(NfoXml::DECLARATION, self::THEIRS, FixedInstallationId::OTHER);
        file_put_contents($this->seriesFile(), $theirs);

        $plan = $this->planSeries();
        self::assertSame(NfoPlanKind::SomeoneElses, $plan->kind);
        self::assertTrue($plan->byAnotherInstallation);
        self::assertSame(NfoPlanKind::NotOwn, $this->planSeries(new NfoWriteOptions(ownOnly: true))->kind);
        $this->write($plan);
        self::assertSame($theirs, file_get_contents($this->seriesFile()));
    }

    /** A reinstall on the same server makes a new name and an empty database, and the files it wrote before are its own. */
    public function testAReinstallInTheSamePlaceKeepsTheFilesTheEarlierInstallationWrote(): void
    {
        $this->sonarr();
        $this->installation = FixedInstallationId::OTHER;
        $this->write($this->planSeries());
        $earlier = (string) file_get_contents($this->seriesFile());
        $this->exec('DELETE FROM nfo_files');

        $this->installation = FixedInstallationId::ID;
        $plan = $this->planSeries(new NfoWriteOptions(ownOnly: true));
        self::assertSame([NfoPlanKind::Change, true, false], [$plan->kind, $plan->byTabularr, $plan->byAnotherInstallation], 'Only the name in the mark changes.');
        $this->write($plan);
        self::assertSame(FixedInstallationId::ID, NfoMark::writer((string) file_get_contents($this->seriesFile())));
        self::assertNotSame($earlier, file_get_contents($this->seriesFile()));

        $this->place = FixedInstallationId::OTHER_PLACE;
        $plan = $this->planSeries();
        self::assertSame([NfoPlanKind::SomeoneElses, true], [$plan->kind, $plan->byAnotherInstallation], 'A copy of the database on another machine has the name and another home.');
        $this->installation = FixedInstallationId::OTHER;
        self::assertSame(NfoPlanKind::SomeoneElses, $this->planSeries()->kind, 'So has a settings file imported there.');
    }

    public function testReplaceTakesItAndTheOtherInstallationThenLeavesThisOnesAlone(): void
    {
        $this->sonarr();
        $theirs = NfoMark::marked(NfoXml::DECLARATION, self::THEIRS, FixedInstallationId::OTHER);
        file_put_contents($this->seriesFile(), $theirs);

        $replace = $this->planSeries(new NfoWriteOptions(replacesOthers: true));
        self::assertSame(NfoPlanKind::Replace, $replace->kind);
        self::assertSame($theirs, file_get_contents($this->write($replace)), 'Their file is in the trash.');
        $ours = (string) file_get_contents($this->seriesFile());
        self::assertSame(FixedInstallationId::ID, NfoMark::writer($ours));
        self::assertSame(NfoPlanKind::Same, $this->planSeries()->kind);

        $this->installation = FixedInstallationId::OTHER;
        $this->place = FixedInstallationId::OTHER_PLACE;
        $plan = $this->planSeries();
        self::assertSame([NfoPlanKind::SomeoneElses, true], [$plan->kind, $plan->byAnotherInstallation]);
        $this->write($plan);
        self::assertSame($ours, file_get_contents($this->seriesFile()));
    }

    public function testTheNameIsPartOfWhatTheHashHolds(): void
    {
        $ours = NfoMark::marked(NfoXml::DECLARATION, self::THEIRS, FixedInstallationId::ID);

        self::assertTrue(NfoMark::holds($ours, FixedInstallationId::ID));
        self::assertFalse(NfoMark::holds($ours, FixedInstallationId::OTHER));
        self::assertNull(NfoMark::writer(str_replace(FixedInstallationId::ID, FixedInstallationId::OTHER, $ours)), 'A name changed by hand is a change.');
        self::assertFalse(NfoMark::holds($ours, ''));
    }

    /**
     * A file the builds of 2026-11-24 to 26 wrote names no installation. Only their tester has such files, so
     * the installation that reads one takes it, and writes it again with its name and home. A changed one is theirs.
     */
    public function testAMarkWithoutAnInstallationIsTheReadersOwn(): void
    {
        $this->sonarr();
        $declaration = NfoXml::DECLARATION . "\n";
        $lead = '<!-- Written by Tabularr, which writes it again while nobody changes it. ';
        $nameless = $declaration . $lead . hash('xxh128', $declaration . self::THEIRS) . " -->\n" . self::THEIRS;
        file_put_contents($this->seriesFile(), $nameless);

        $plan = $this->planSeries(new NfoWriteOptions(ownOnly: true));
        self::assertSame([NfoPlanKind::Change, true, false], [$plan->kind, $plan->byTabularr, $plan->byAnotherInstallation]);
        $this->write($plan);
        $written = (string) file_get_contents($this->seriesFile());
        self::assertSame([FixedInstallationId::ID, FixedInstallationId::PLACE], [NfoMark::writer($written), NfoMark::place($written)]);

        file_put_contents($this->seriesFile(), str_replace('Theirs', 'Mine', $nameless));
        self::assertSame(NfoPlanKind::SomeoneElses, $this->planSeries()->kind);
    }

    public function testWithoutItsNameAnInstallationJudgesNoFile(): void
    {
        file_put_contents($this->seriesFile(), NfoMark::marked(NfoXml::DECLARATION, self::THEIRS, FixedInstallationId::ID));
        $this->installation = '';

        self::assertTrue($this->disk()->read($this->seriesFile())->isFailure());
    }
}
