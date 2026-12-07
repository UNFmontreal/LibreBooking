<?php

declare(strict_types=1);

namespace LibreBooking\Tests\Plugins\MRI;

use LibreBooking\Mri\ScreeningLinks;
use TestBase;

class ScreeningLinksTest extends TestBase
{
    private const RESPONSE_LINK = '[LS_BASEURL]/index.php/responses/viewquexmlpdf?surveyId=[SurveyID]&id=[RESPONSE_ID]';

    public function testSurveyTokenUrlIsStoredWithoutIndexPhp()
    {
        $this->assertSame('https://ls/12/token/REF-1', ScreeningLinks::surveyTokenUrl('https://ls', 12, 'REF-1'));
    }

    public function testIndexedSurveyTokenUrlIncludesIndexPhp()
    {
        $this->assertSame('https://ls/index.php/12/token/REF-1', ScreeningLinks::indexedSurveyTokenUrl('https://ls', 12, 'REF-1'));
    }

    public function testResponseUrlLeadsToTheQuexmlPdfOfTheResponse()
    {
        $this->assertSame(
            'https://ls/index.php/responses/viewquexmlpdf?surveyId=12&id=345',
            ScreeningLinks::responseUrl(self::RESPONSE_LINK, 'https://ls', 12, 345)
        );
    }

    public function testResponseUrlFollowsTheConfiguredTemplate()
    {
        $this->assertSame(
            'https://ls/index.php/admin/responses/sa/viewquexmlpdf/surveyid/12/id/345',
            ScreeningLinks::responseUrl('[LS_BASEURL]/index.php/admin/responses/sa/viewquexmlpdf/surveyid/[SurveyID]/id/[RESPONSE_ID]', 'https://ls', 12, 345)
        );
    }
}
