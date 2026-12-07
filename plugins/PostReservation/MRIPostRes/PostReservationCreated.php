<?php

use LibreBooking\Mri\MriMessages;
use LibreBooking\Mri\MriReservationContext;
use LibreBooking\Mri\ScreeningLinks;

/**
 * Post-reservation work for a newly created reservation.
 *
 * Registers the screening and logbook participants, sets the reservation status, and writes the screening and logbook
 * links shown on the reservation.
 */
class PostReservationCreated extends MRIPostResNotifier
{
    protected function process($reservationSeries, MriReservationContext $context): void
    {
        $this->withLimesurvey(function ($lsClient, string $sessionKey) use ($reservationSeries, $context): void {
            $surveyId = MriPostResSettings::screeningSurveyId();
            $instance = null;

            foreach ($reservationSeries->Instances() as $instance) {
                $this->ensureLogbookParticipant($lsClient, $sessionKey, $instance->ReferenceNumber());

                if ($context->createParticipant) {
                    $this->registerParticipant(
                        $lsClient,
                        $sessionKey,
                        $surveyId,
                        $context->screening->participantName,
                        $instance->ReferenceNumber(),
                        $context->caregiverScreening + 1
                    );
                }

                $status = $context->screening->completed ? ReservationStatus::Created : ReservationStatus::Pending;
                MriSeriesStatus::set($reservationSeries->SeriesId(), $status);

                if ($context->screening->completed) {
                    $this->storeCompletedScreening($reservationSeries, $instance, $context, $lsClient, $sessionKey, $surveyId);
                } else {
                    $this->storePendingScreening($reservationSeries, $instance, $context, $surveyId);
                }
            }

            if ($instance !== null) {
                $reservationId = $instance->ReservationId() ?? MriOperator::reservationIdByReference($instance->ReferenceNumber());
                if ($reservationId !== null) {
                    MriOperator::syncForNewInstance((int) $this->operatorUserId($reservationSeries), (int) $reservationId);
                }
            }
        });
    }

    private function storeCompletedScreening($reservationSeries, $instance, MriReservationContext $context, $lsClient, string $sessionKey, int $surveyId): void
    {
        $seriesId = $reservationSeries->SeriesId();
        $token = $this->participantToken($context, $instance);
        $phantom = $this->isPhantom($reservationSeries);

        if ($phantom) {
            Log::Debug('Validating screening because its a phantom');
            MriAttributeValues::set($seriesId, MriPostResSettings::screeningValidAttributeId(), '1');
            $responseIds = [0, 0];
        } else {
            $responseIds = $this->screeningResponseIds(
                lsClient: $lsClient,
                sessionKey: $sessionKey,
                token: $token,
                surveyId: $surveyId,
                reference: $instance->ReferenceNumber()
            );
        }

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

        MriAttributeValues::replaceIfPresent(
            $seriesId,
            MriPostResSettings::screeningLinkAttributeId(),
            $this->completedScreeningLink($surveyId, $responseIds, $token)
        );
    }

    private function storePendingScreening($reservationSeries, $instance, MriReservationContext $context, int $surveyId): void
    {
        // no survey to fill (the screening was cancelled): the stored link is left as it is
        if (!$context->showScreeningLink) {
            return;
        }

        $linkText = MriMessages::text(MriMessages::SCREENING_LINK_TEXT);
        $token = $this->participantToken($context, $instance);
        $baseUrl = MriPostResSettings::lsBaseUrl();

        $url = ScreeningLinks::indexedSurveyTokenUrl($baseUrl, $surveyId, $token);
        echo MriMessages::text(MriMessages::SCREENING_LINK_PRE_TEXT)
            . '<a href="' . $url . '">' . $linkText . '</a><br>';

        MriAttributeValues::replaceIfPresent(
            $reservationSeries->SeriesId(),
            MriPostResSettings::screeningLinkAttributeId(),
            ScreeningLinks::surveyTokenUrl($baseUrl, $surveyId, $token)
        );
    }
}
