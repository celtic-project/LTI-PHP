<?php
declare(strict_types=1);

namespace ceLTIc\LTI\Service;

use ceLTIc\LTI\User;
use ceLTIc\LTI\AssessmentControlAction;
use ceLTIc\LTI\ResourceLink;
use ceLTIc\LTI\Util;

/**
 * Class to implement the Assessment Control service
 *
 * @author  Stephen P Vickers <stephen@spvsoftwareproducts.com>
 * @copyright  SPV Software Products
 * @license  http://www.gnu.org/licenses/lgpl.html GNU Lesser General Public License, version 3
 */
class AssessmentControl extends Service
{

    /**
     * Media type for the Assessment Control service.
     */
    public const MEDIA_TYPE_ASSESSMENT_CONTROL = 'application/vnd.ims.lti-ap.v1.control+json';

    /**
     * Access scope.
     *
     * @var string $SCOPE
     */
    public static string $SCOPE = 'https://purl.imsglobal.org/spec/lti-ap/scope/control.all';

    /**
     * Resource link for this service request.
     *
     * @var ResourceLink $resourceLink
     */
    private ?ResourceLink $resourceLink = null;

    /**
     * Class constructor.
     *
     * @param ResourceLink $resourceLink  Resource link object for this service request
     * @param string $endpoint            Service endpoint
     */
    public function __construct(ResourceLink $resourceLink, string $endpoint)
    {
        parent::__construct($resourceLink->getPlatform(), $endpoint);
        $this->resourceLink = $resourceLink;
        $this->scope = self::$SCOPE;
        $this->mediaType = self::MEDIA_TYPE_ASSESSMENT_CONTROL;
    }

    /**
     * Submit an assessment control action.
     *
     * @param AssessmentControlAction $assessmentControlAction  AssessmentControlAction object
     * @param User $user                                        User object
     * @param int $attemptNumber                                Attempt number
     *
     * @return string|false  Value of the status response, or false if not successful
     */
    public function submitAction(AssessmentControlAction $assessmentControlAction, User $user, int $attemptNumber): string|false
    {
        $status = false;
        $json = [
            'user' => [
                'iss' => $this->resourceLink->getPlatform()->platformId,
                'sub' => $user->ltiUserId
            ],
            'resource_link' => [
                'id' => $this->resourceLink->ltiResourceLinkId
            ],
            'attempt_number' => $attemptNumber,
            'action' => $assessmentControlAction->getAction(),
            'incident_time' => gmdate('Y-m-d\TH:i:s\Z', $assessmentControlAction->getDate()->getTimestamp()),
            'incident_severity' => $assessmentControlAction->getSeverity()
        ];
        if (!empty($assessmentControlAction->extraTime)) {
            $json['extra_time'] = $assessmentControlAction->extraTime;
        }
        if (!empty($assessmentControlAction->code)) {
            $json['reason_code'] = $assessmentControlAction->code;
        }
        if (!empty($assessmentControlAction->message)) {
            $json['reason_msg'] = $assessmentControlAction->message;
        }
        $data = Util::jsonEncode($json);
        $http = $this->send('POST', null, $data);
        if ($http->ok && Util::isObject($http->responseJson, 'Response body')) {
            $http->ok = !empty($http->responseJson->status) && is_string($http->responseJson->status);
            if ($http->ok) {
                $status = $http->responseJson->status;
            }
        }

        return $status;
    }

}
