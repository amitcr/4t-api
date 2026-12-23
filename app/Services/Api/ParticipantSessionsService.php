<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Services\Http\BaseHttpService;

/**
 * ParticipantSessionsService
 *
 * The three session operations the api uses (GraphQL):
 *   create()                             → createParticipantSession (POST /assessments)
 *   completeNeedsAssessmentWithChoices() → completeNeedsAssessment with the choices (needs-assessment-complete)
 *   getPDFReportSnapshot()               → getParticipantSession snapshot (PDF reports, abandoned follow-up)
 * The session is started and completed by Plugin 1 (MyTemperament_Participant_Sessions_API).
 *
 * @since 2.0
 */
class ParticipantSessionsService extends BaseHttpService
{
    public function create(array $data)
    {
        $gql = 'mutation CreateParticipantSession($input: CreateParticipantSessionInput!) {
            createParticipantSession(input: $input) {
                id editionId
                selfAssessmentSurveyId
            }
        }';

        $input = [
            'participantId'  => (string) ($data['participantId']  ?? ''),
            'applicationUid' => (string) ($data['applicationUid'] ?? ''),
        ];

        if (!empty($data['editionId'])) {
            $input['editionId'] = (string) $data['editionId'];
        }

        return $this->graphqlClient->graphql($gql, ['input' => $input]);
    }

    /**
     * Complete the needs assessment and save all choice responses in one mutation.
     *
     * @param string $sessionId Remote session UUID.
     * @param array  $responses [['choiceId' => '...', 'priority' => 1], ...]
     * @return object|null Returns completeNeedsAssessment payload or null on error.
     */
    public function completeNeedsAssessmentWithChoices(string $sessionId, array $responses): ?object
    {
        $gql = 'mutation CompleteNeedsAssessment($id: ID!, $input: CompleteNeedsAssessmentInput!) {
            completeNeedsAssessment(id: $id, input: $input) {
                id
                needsAssessmentCompletedAt
            }
        }';

        return $this->graphqlClient->graphql($gql, [
            'id'    => $sessionId,
            'input' => ['responses' => $responses],
        ]);
    }

    /**
     * Fetches the complete session snapshot needed to generate the PDF report.
     * One query replaces the previous multi-step REST + GraphQL fetches.
     *
     * Returns the raw getParticipantSession object containing:
     *   ->selfAssessmentResults->data[0]    (rating scores + ranked temperaments + pattern titles)
     *   ->selfAssessmentResponses->data[]   (mostChoice/leastChoice titles)
     *   ->needsAssessmentResponses->data[]  (choice title + priority)
     *
     * @param string $sessionId Remote participant session UUID.
     * @return object|null
     */
    public function getPDFReportSnapshot(string $sessionId): ?object
    {
        $gql = 'query GetPDFReportSnapshot($id: ID!) {
            getParticipantSession(id: $id) {
                selfAssessmentResults {
                    data {
                        id
                        dSocialRating dSocialRatingScore
                        iSocialRating iSocialRatingScore
                        sSocialRating sSocialRatingScore
                        cSocialRating cSocialRatingScore
                        dHistoricalRating dHistoricalRatingScore
                        iHistoricalRating iHistoricalRatingScore
                        sHistoricalRating sHistoricalRatingScore
                        cHistoricalRating cHistoricalRatingScore
                        dPreferenceRating dPreferenceRatingScore
                        iPreferenceRating iPreferenceRatingScore
                        sPreferenceRating sPreferenceRatingScore
                        cPreferenceRating cPreferenceRatingScore
                        preferenceRankedTemperaments
                        socialPatternTitle
                        historicalPatternTitle
                        preferencePatternTitle
                        coachOverrides{
                            id
							patternTitle
							rankedTemperaments
							dRating dRatingScore   
							iRating iRatingScore 
							sRating sRatingScore
							cRating cRatingScore
						}
                    }
                }
                selfAssessmentResponses {
					data {
						id
						mostChoiceId
						leastChoiceId
						questionPath
						mostChoice { title temperament }
						leastChoice { title temperament }
					}
				}
                needsAssessmentResponses {
                    data {
                        priority
                        choice { title }
                    }
                }
            }
        }';

        $res = $this->graphqlClient->graphql($gql, ['id' => $sessionId]);

        return $res->getParticipantSession ?? null;
    }

}
