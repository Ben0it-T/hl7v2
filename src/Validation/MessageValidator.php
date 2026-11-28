<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Model\Message;
use HL7v2\Profile\MessageProfile;
use HL7v2\Validation\Check;
use HL7v2\Validation\CheckRecorder;
use HL7v2\Validation\Content\ContentChecker;
use HL7v2\Validation\Element\SegmentElementBuilder;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\Structure\StructureChecker;
use HL7v2\Validation\Structure\StructureMatcher;
use HL7v2\Validation\ValidationOutcome;
use HL7v2\Validation\ValidationResult;

/**
 * Validates a message against a message profile of the normalized format:
 * structure > elements of each segment > problems met while parsing > content pass
 * A problem met while parsing is attached to the element its location gives
 * (MSH-18), otherwise to the segment it is located on.
 *
 * Every check is recorded through one CheckRecorder: the TestReport and the
 * findings of the result, with the severities of the rules of the profile
 * directory.
 */
final class MessageValidator
{
    /**
     * Validate a message.
     *
     * @param Message $message
     * @param MessageProfile $profile Message profile of the message (ProfileDirectory::messageProfile()).
     *
     * @return ValidationOutcome The result (TestReport, findings) and the Profiled message.
     */
    public function validate(Message $message, MessageProfile $profile): ValidationOutcome
    {
        $result = new ValidationResult($profile->structure);
        $recorder = new CheckRecorder($profile->directory->rules, $result);

        $tree = (new StructureMatcher())->match($profile->root, $message);
        $profiled = (new StructureChecker())->check($tree, $recorder);
        (new SegmentElementBuilder($profile->directory, $message))->build($profiled);

        foreach ($message->getParseIssues() as $issue) {
            $segment = $issue->location === null ? null : $profiled->segmentOf($issue->location);
            $check = new Check(
                'Parse', false, $issue->message, FindingType::ParseIssue,
                $issue->location, null, $segment?->position
            );
            $recorded = $recorder->record($check);
            $element = $issue->location === null ? null : $profiled->elementAt($issue->location);
            if ($element !== null) {
                $element->attachCheck($recorded);
            } elseif ($segment !== null) {
                $profiled->attachCheck($segment, $recorded);
            }
        }

        (new ContentChecker($profile->directory))->check($profiled, $message, $recorder);

        return new ValidationOutcome($result, $profiled);
    }
}
