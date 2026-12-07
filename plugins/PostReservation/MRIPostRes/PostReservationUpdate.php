<?php

use LibreBooking\Mri\MriMessages;
use LibreBooking\Mri\LogbookQuestions;
use LibreBooking\Mri\LogbookUpdate;
use LibreBooking\Mri\MriReservationContext;
use LibreBooking\Mri\ScreeningLinks;
use LibreBooking\Mri\MriTime;

/**
 * Post-reservation work for an updated reservation.
 *
 * Keeps the operator, LimeSurvey participant and responses, logbook entry and screening links in step with the
 * change. Responses are cleaned up when the screening was repeated or the resource changed.
 */
class PostReservationUpdate extends MRIPostResNotifier
{
    /**
     * Columns requested when looking up a participant.
     */

    /**
     * Logbook tokens are zero padded to this length.
     */
    private const LOGBOOK_TOKEN_LENGTH = 23;

    private const LOGBOOK_TIME_FORMAT = 'Y-m-d H:i';

    protected function process($reservationSeries, MriReservationContext $context): void
    {
        $this->withLimesurvey(function ($lsClient, string $sessionKey) use ($reservationSeries, $context): void {
            $surveyId = MriPostResSettings::screeningSurveyId();
            $seriesId = $reservationSeries->SeriesId();
            $cancelled = $this->hasTechnicalIssue($reservationSeries);
            $reference = $reservationSeries->CurrentInstance()->ReferenceNumber();

            // the participant changes decided before the save come first, as the later steps work on the result
            if ($context->handover !== null) {
                $this->applyHandover($lsClient, $sessionKey, $surveyId, $reference, $context->handover);
            }
            if ($context->participantUpdate !== null) {
                $lsClient->setParticipantProperties($sessionKey, $surveyId, ['token' => $reference], $context->participantUpdate);
            }

            $this->addLogbookEntry($lsClient, $sessionKey, $reservationSeries, $context, $cancelled);

            foreach ($reservationSeries->Instances() as $instance) {
                if ($this->isPhantom($reservationSeries)) {
                    Log::Debug('Validating screening because its a phantom');
                    MriAttributeValues::set($seriesId, MriPostResSettings::screeningValidAttributeId(), '1');
                }

                $status = $context->screening->completed ? ReservationStatus::Created : ReservationStatus::Pending;
                MriSeriesStatus::set($seriesId, $status);

                if (!$cancelled) {
                    MriOperator::syncForInstance($this->operatorUserId($reservationSeries), $instance->ReservationId());
                }

                if ($context->createParticipant) {
                    // a caregiver screening can be used twice
                    $this->registerParticipant(
                        $lsClient,
                        $sessionKey,
                        $surveyId,
                        $context->screening->participantName,
                        $instance->ReferenceNumber(),
                        $context->caregiverScreening ? 2 : 1
                    );
                }

                if ($context->deleteResponses) {
                    foreach ($lsClient->responseIds($sessionKey, $surveyId, $instance->ReferenceNumber()) as $responseId) {
                        $lsClient->deleteResponse($sessionKey, $surveyId, $responseId);
                    }
                }

                if ($context->deleteParticipantId !== null) {
                    $lsClient->deleteParticipants($sessionKey, $surveyId, [$context->deleteParticipantId]);
                }

                if ($context->screening->completed) {
                    $this->storeCompletedScreening($reservationSeries, $instance, $lsClient, $sessionKey, $context, $surveyId);
                } else {
                    $this->storePendingScreening($reservationSeries, $instance, $context, $surveyId);
                }
            }
        });
    }

    /**
     * Adds the logbook entry for this update, when there is one.
     *
     * A technical issue is recorded against the reservation's own logbook participant. A reservation that
     * was moved or shortened shortly before it starts gets a new logbook participant and records the previous times.
     */
    private function addLogbookEntry($lsClient, string $sessionKey, $series, MriReservationContext $context, bool $cancelled): void
    {
        $current = $series->CurrentInstance();
        $reference = $current->ReferenceNumber();
        $start = MriTime::fromDate($current->StartDate());
        $end = MriTime::fromDate($current->EndDate());
        $logbookSurveyId = MriPostResSettings::logbookSurveyId();

        if ($cancelled) {
            $token = $reference;
            $this->ensureLogbookParticipant($lsClient, $sessionKey, $token);
            $comments = $series->Description() . ' Associated Token: ' . $reference;
            $startDate = 'Date: ' . (clone $start)->setTime(0, 0, 0)->format('Y-m-d');
            $startTime = $start->format(self::LOGBOOK_TIME_FORMAT);
            $endTime = $end->format(self::LOGBOOK_TIME_FORMAT);
            $scanDone = 'N';
            $technicalIssue = 'Y';
            $updated = 'N';
        } else {
            if ($context->previousStart === null || $context->previousEnd === null) {
                return;
            }
            $update = LogbookUpdate::detect($context->previousStart, $context->previousEnd, $start, $end, new DateTime('NOW'));
            if ($update === null) {
                return;
            }

            $token = $this->nextFreeLogbookToken($lsClient, $sessionKey, $logbookSurveyId);
            $lsClient->addParticipants($sessionKey, $logbookSurveyId, [['token' => $token]]);
            $comments = $series->Description() . $update->commentSuffix . ' Associated Token: ' . $reference;
            $startDate = 'Date: ' . $context->previousStart->format('Y-m-d');
            $startTime = $context->previousStart->format(self::LOGBOOK_TIME_FORMAT);
            $endTime = $update->endTime;
            $scanDone = 'N';
            $technicalIssue = 'N';
            $updated = 'Y';
        }

        $answers = $this->logbookAnswers($lsClient, $sessionKey, $token, [
            LogbookQuestions::COMMENTS => $comments,
            LogbookQuestions::SCAN_DONE => $scanDone,
            LogbookQuestions::UNF_TECHNICAL_ISSUE => $technicalIssue,
            LogbookQuestions::UPDATE_7_DAYS => $updated,
            LogbookQuestions::PROTOCOL => $series->Title(),
            LogbookQuestions::OPERATOR => $this->operatorName($series),
            LogbookQuestions::RA => $this->researchAssociate($series),
            LogbookQuestions::URL_ID => 0,
            LogbookQuestions::PATIENT_ID => $this->sessionName($series),
            LogbookQuestions::CURR_DATE => $startDate,
            LogbookQuestions::START_TIME => $startTime,
            LogbookQuestions::END_TIME => $endTime,
        ]);
        $lsClient->addResponse($sessionKey, $logbookSurveyId, $answers);

        if ($cancelled) {
            $lsClient->setParticipantProperties(
                $sessionKey,
                $logbookSurveyId,
                ['token' => $token],
                ['completed' => 'Y', 'usesleft' => 0]
            );
        }
    }

    /**
     * The first logbook token, from 1 upwards, that LimeSurvey does not know yet.
     */
    private function nextFreeLogbookToken($lsClient, string $sessionKey, int $logbookSurveyId): string
    {
        $number = 1;
        $participant = $lsClient->participant(
            $sessionKey,
            $logbookSurveyId,
            ['token' => self::padToken($number)]
        );

        while (isset($participant['token'])) {
            $number++;
            $participant = $lsClient->participant(
                $sessionKey,
                $logbookSurveyId,
                ['token' => self::padToken($number)]
            );
        }

        return self::padToken($number);
    }

    private function storeCompletedScreening($reservationSeries, $instance, $lsClient, string $sessionKey, MriReservationContext $context, int $surveyId): void
    {
        $seriesId = $reservationSeries->SeriesId();

        // the logbook link opens the logbook of the token, so the participant has to exist
        $token = $this->participantToken($context, $instance);
        $this->ensureLogbookParticipant($lsClient, $sessionKey, $token);
        $phantom = $this->isPhantom($reservationSeries);
        $reference = $instance->ReferenceNumber();
        $participant = $token === $reference ? 'own' : 'shared with its study';
        Log::Debug('MRI: completed screening of %s, participant %s, phantom %s', $reference, $participant, $phantom ? 'yes' : 'no');
        $responseIds = $phantom
            ? [0, 0]
            : $this->screeningResponseIds(
                lsClient: $lsClient,
                sessionKey: $sessionKey,
                token: $token,
                surveyId: $surveyId,
                reference: $reference,
                removeIncomplete: true
            );

        MriAttributeValues::set(
            $seriesId,
            MriPostResSettings::logbookLinkAttributeId(),
            $this->logbookLink($reservationSeries, $instance, $responseIds, $token)
        );

        // a phantom has no screening, so it shows no screening link at all
        if ($phantom) {
            MriAttributeValues::remove($seriesId, MriPostResSettings::screeningLinkAttributeId());
            return;
        }

        MriAttributeValues::set(
            $seriesId,
            MriPostResSettings::screeningLinkAttributeId(),
            $this->completedScreeningLink($surveyId, $responseIds, $token)
        );
    }

    private function storePendingScreening($reservationSeries, $instance, MriReservationContext $context, int $surveyId): void
    {
        // no survey to fill (the screening was cancelled as a technical issue): the stored link is left as it is
        if (!$context->showScreeningLink) {
            return;
        }

        $linkText = MriMessages::text(MriMessages::SCREENING_LINK_TEXT);
        $url = ScreeningLinks::surveyTokenUrl(MriPostResSettings::lsBaseUrl(), $surveyId, $this->participantToken($context, $instance));

        echo '<br>' . MriMessages::text(MriMessages::SCREENING_LINK_PRE_TEXT)
            . '<a href="' . $url . '">' . $linkText . '</a><br>';

        MriAttributeValues::set($reservationSeries->SeriesId(), MriPostResSettings::screeningLinkAttributeId(), $url);
    }

    private static function padToken(int $number): string
    {
        return str_pad((string) $number, self::LOGBOOK_TOKEN_LENGTH, '0', STR_PAD_LEFT);
    }
}
