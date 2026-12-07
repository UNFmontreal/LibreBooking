<?php

declare(strict_types=1);

namespace LibreBooking\Mri;

/**
 * Values stored in the screening custom attribute of a reservation.
 *
 * The screening link leads to the survey to fill while the screening is open, and to the read-only queXML PDF of the
 * response once it is completed. A phantom has no screening and no screening link.
 *
 * Attributes hold plain text or a plain URL. Templates escape the value and turn URLs into links on display,
 * so no HTML is stored.
 */
final class ScreeningLinks
{
    /**
     * Survey token page of the participant, stored as the screening link while the screening is open.
     */
    public static function surveyTokenUrl(string $baseUrl, int $surveyId, string $token): string
    {
        return $baseUrl . '/' . $surveyId . '/token/' . $token;
    }

    /**
     * Survey token page as shown in the create-path notice (the URL includes index.php).
     */
    public static function indexedSurveyTokenUrl(string $baseUrl, int $surveyId, string $token): string
    {
        return $baseUrl . '/index.php/' . $surveyId . '/token/' . $token;
    }

    /**
     * The response of the screening in the LimeSurvey administration, stored as the screening link once it is
     * completed.
     *
     * @param string $template the link.to.screening.response setting, with [LS_BASEURL], [SurveyID] and [RESPONSE_ID]
     */
    public static function responseUrl(string $template, string $baseUrl, int $surveyId, int $responseId): string
    {
        return strtr($template, [
            '[LS_BASEURL]' => $baseUrl,
            '[SurveyID]' => (string) $surveyId,
            '[RESPONSE_ID]' => (string) $responseId,
        ]);
    }
}
