<?php

use LibreBooking\Mri\MriReservationContext;
use LibreBooking\Mri\ScreeningPlanner;

/**
 * Plans the LimeSurvey changes for the deletion of a reservation of a monitored resource and attaches them to the
 * series as an MriReservationContext for the post-reservation notifications.
 *
 * The LimeSurvey work of a deletion runs once the reservation is deleted, and cannot undo it. So when LimeSurvey cannot
 * be reached, or the logbook entry of the cancellation could not be written, the deletion is refused. A reservation
 * without a session name or a matching study has nothing to change in LimeSurvey, and is deleted without a context.
 */
class LimesurveyScreeningDeletion implements IReservationValidationService
{
    private IReservationValidationService $serviceToDecorate;
    private LimesurveyScreeningSettings $settings;
    /**
     * @var callable(): \LibreBooking\Studies\StudyCatalog loads the studies when they are first needed
     */
    private $studies;
    private ScreeningPlanner $planner;

    /**
     * @var (callable(): void)|null
     */
    private $checkLogbook;

    /**
     * @param (callable(): void)|null $checkLogbook throws a RuntimeException when the logbook entry of the cancellation
     *        could not be written
     */
    public function __construct(
        IReservationValidationService $serviceToDecorate,
        LimesurveyScreeningSettings $settings,
        callable $studies,
        ScreeningPlanner $planner,
        ?callable $checkLogbook = null
    ) {
        $this->serviceToDecorate = $serviceToDecorate;
        $this->settings = $settings;
        $this->studies = $studies;
        $this->planner = $planner;
        $this->checkLogbook = $checkLogbook;
    }

    public function Validate($series, $retryParameters = null)
    {
        $result = $this->serviceToDecorate->Validate($series, $retryParameters);
        if (!$result->CanBeSaved()) {
            return $result;
        }

        $resourceIds = array_map('intval', $series->AllResourceIds());
        if (empty(array_intersect($resourceIds, $this->settings->monitoredResourceIds))) {
            return $result;
        }

        $sessionName = trim((string) $series->GetAttributeValue($this->settings->sessionNameAttributeId));
        $studies = ($this->studies)();
        if ($sessionName === '' || !$studies->isAvailable()) {
            Log::Error('LimesurveyScreeningPre could not plan the screening of a deleted reservation without a session name or studies');
            return $result;
        }

        $match = $studies->find($sessionName);
        if ($match === null) {
            return $result;
        }

        try {
            $facts = LimesurveyReservationFacts::fromSeries($series, $this->settings, $match, $sessionName);
            MriReservationContext::attach($series, $this->planner->forDeletion($facts));

            if ($this->checkLogbook !== null) {
                ($this->checkLogbook)();
            }
        } catch (RuntimeException $ex) {
            Log::Error('LimesurveyScreeningPre refuses the deletion, LimeSurvey is not ready for it. Error=%s', $ex->getMessage());
            return new ReservationValidationResult(false, [$this->settings->unavailableMessage]);
        }

        return $result;
    }
}
