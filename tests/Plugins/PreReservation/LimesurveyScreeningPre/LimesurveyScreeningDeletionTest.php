<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'lib/Application/Reservation/Validation/namespace.php');
require_once(ROOT_DIR . 'plugins/PreReservation/LimesurveyScreeningPre/LimesurveyScreeningPre.php');

use LibreBooking\Limesurvey\Participant;
use LibreBooking\Mri\MriReservationContext;
use LibreBooking\Mri\ParticipantDirectory;
use LibreBooking\Mri\ScreeningPlanner;
use LibreBooking\Studies\StudyCatalog;

class LimesurveyScreeningDeletionTest extends TestBase
{
    private const URL = 'https://example.test/studies.json';
    private const JSON = '{"ant": {"regex": "^(ANT)_([0-9]{3})$", "multisession": 0}}';
    private const RESOURCE = 10;
    private const OTHER_RESOURCE = 99;
    private const SESSION_ATTRIBUTE = 5;
    private const PHANTOM_ATTRIBUTE = 6;
    private const UNF_ATTRIBUTE = 8;
    private const MSG_UNAVAILABLE = 'unavailable';

    private string $cacheFile;

    public function setUp(): void
    {
        parent::setUp();
        $this->cacheFile = sys_get_temp_dir() . '/limesurvey-deletion-test-' . uniqid() . '.json';
    }

    public function tearDown(): void
    {
        if (is_file($this->cacheFile)) {
            unlink($this->cacheFile);
        }
        parent::tearDown();
    }

    public function testDeletionIsAllowedAndPlannedWhenLimesurveyIsReady()
    {
        $series = $this->series([self::RESOURCE]);

        $result = $this->deletion($this->directory(), fn () => null)->Validate($series);

        $this->assertTrue($result->CanBeSaved());
        $this->assertNotNull(MriReservationContext::for($series));
    }

    /**
     * The cancellation is written to the logbook once the reservation is deleted, and cannot undo the deletion.
     */
    public function testDeletionIsDeniedWhenTheLogbookIsNotReady()
    {
        $check = fn () => throw new RuntimeException('Invalid Column names supplied');

        $result = $this->deletion($this->directory(), $check)->Validate($this->series([self::RESOURCE]));

        $this->assertFalse($result->CanBeSaved());
        $this->assertSame([self::MSG_UNAVAILABLE], $result->GetErrors());
    }

    public function testDeletionIsDeniedWhenLimesurveyCannotBeReached()
    {
        $directory = new class () implements ParticipantDirectory {
            public function participant(array $query): ?Participant
            {
                throw new RuntimeException('LimeSurvey did not return a session key');
            }
        };

        $result = $this->deletion($directory, fn () => null)->Validate($this->series([self::RESOURCE]));

        $this->assertFalse($result->CanBeSaved());
        $this->assertSame([self::MSG_UNAVAILABLE], $result->GetErrors());
    }

    public function testDeletionOfAnotherResourceDoesNotCheckLimesurvey()
    {
        $check = fn () => throw new RuntimeException('not expected');

        $result = $this->deletion($this->directory(), $check)->Validate($this->series([self::OTHER_RESOURCE]));

        $this->assertTrue($result->CanBeSaved());
    }

    private function directory(): ParticipantDirectory
    {
        return new class () implements ParticipantDirectory {
            public function participant(array $query): ?Participant
            {
                return new Participant('REF-1', '4', 'ANT_001', false);
            }
        };
    }

    private function deletion(ParticipantDirectory $directory, callable $checkLogbook): LimesurveyScreeningDeletion
    {
        $base = $this->createMock(IReservationValidationService::class);
        $base->method('Validate')->willReturn(new ReservationValidationResult());

        $settings = new LimesurveyScreeningSettings(
            monitoredResourceIds: [self::RESOURCE],
            sessionNameAttributeId: self::SESSION_ATTRIBUTE,
            phantomAttributeId: self::PHANTOM_ATTRIBUTE,
            sessionNameRequiredMessage: 'required',
            invalidSessionNameMessage: 'invalid session name',
            unavailableMessage: self::MSG_UNAVAILABLE,
            unfTechnicalIssueAttributeId: self::UNF_ATTRIBUTE,
        );

        $studies = fn (): StudyCatalog => StudyCatalog::fromDownload(self::URL, 3600, $this->cacheFile, fn (string $url): ?string => self::JSON);
        $planner = new ScreeningPlanner($directory, self::SESSION_ATTRIBUTE, fn (): ?string => null);

        return new LimesurveyScreeningDeletion($base, $settings, $studies, $planner, $checkLogbook);
    }

    /**
     * @param int[] $resourceIds
     */
    private function series(array $resourceIds): object
    {
        return new class ($resourceIds) {
            public function __construct(private array $resourceIds)
            {
            }

            public function AllResourceIds()
            {
                return $this->resourceIds;
            }

            public function GetAttributeValue($customAttributeId)
            {
                return $customAttributeId === LimesurveyScreeningDeletionTest::sessionAttribute() ? 'ANT_001' : null;
            }

            public function CurrentInstance()
            {
                return new class () {
                    public function ReferenceNumber()
                    {
                        return 'REF-1';
                    }

                    public function StartDate()
                    {
                        return Date::Create(2026, 12, 10, 14, 0, 0, 'UTC');
                    }

                    public function EndDate()
                    {
                        return Date::Create(2026, 12, 10, 15, 0, 0, 'UTC');
                    }
                };
            }
        };
    }

    public static function sessionAttribute(): int
    {
        return self::SESSION_ATTRIBUTE;
    }
}
