<?php

use LibreBooking\Limesurvey\Participant;
use LibreBooking\Limesurvey\RemoteControl;
use LibreBooking\Mri\LogbookQuestions;
use LibreBooking\Mri\ParticipantDirectory;

/**
 * Looks up screening participants in the screening survey through the LimeSurvey remote control.
 */
class LimesurveyParticipantGateway implements ParticipantDirectory
{
    private RemoteControl $remote;
    private string $baseUrl;
    private int $surveyId;
    private int $logbookSurveyId;

    public function __construct(string $baseUrl, string $user, string $password, int $surveyId, int $logbookSurveyId = 0)
    {
        $this->remote = new RemoteControl($baseUrl, $user, $password);
        $this->baseUrl = $baseUrl;
        $this->surveyId = $surveyId;
        $this->logbookSurveyId = $logbookSurveyId;
    }

    /**
     * Makes sure LimeSurvey can be reached and the logbook entry of a change can be written, before the change is saved.
     *
     * @throws RuntimeException when LimeSurvey cannot be reached or the logbook questions cannot be found
     */
    public function checkLogbook(): void
    {
        $this->remote->withSession(function (string $sessionKey): void {
            LogbookQuestions::forSurvey($this->baseUrl, $this->logbookSurveyId)->check(
                fn () => $this->remote->listQuestions($sessionKey, $this->logbookSurveyId),
                fn () => $this->remote->fieldmap($sessionKey, $this->logbookSurveyId)
            );
        });
    }

    public function participant(array $query): ?Participant
    {
        return $this->remote->withSession(
            fn (string $sessionKey): ?Participant => Participant::fromProperties(
                $this->remote->participant($sessionKey, $this->surveyId, $query)
            )
        );
    }

    /**
     * @throws RuntimeException when LimeSurvey cannot be reached or rejects the request
     */
    public function participantExists(string $firstname): bool
    {
        return $this->participant(['firstname' => $firstname]) !== null;
    }
}
