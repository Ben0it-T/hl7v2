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
use HL7v2\Validation\Severity;
use HL7v2\Validation\Structure\StructureChecker;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\StructureMatcher;
use HL7v2\Validation\Structure\UnplacedReason;
use HL7v2\Validation\ValidationOutcome;
use HL7v2\Validation\ValidationResult;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Validates a message against a message profile of the normalized format:
 * structure > elements of each segment > problems met while parsing > content pass
 * A problem met while parsing is attached to the element its location gives
 * (MSH-18), otherwise to the segment it is located on.
 *
 * Every check is recorded through one CheckRecorder: the TestReport and the
 * findings of the result, with the severities of the rules of the profile
 * directory.
 *
 * The log tells how the validation went, the TestReport what was checked:
 * - info: its beginning (message, version, profile directory and message
 *   profile) and its outcome (duration, checks, findings by severity, validity);
 * - debug, in debug mode only: the place of each segment in the profile, or
 *   why it has none, then each check (CheckRecorder).
 * Each line is written in full, with a PSR-3 context.
 */
final class MessageValidator
{
    /**
     * @param LoggerInterface $logger
     * @param bool $debug Log the place of each segment and each check.
     */
    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly bool $debug = false
    ) {
        //
    }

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
        $start = hrtime(true);
        $this->logBeginning($message, $profile);

        $result = new ValidationResult($profile->structure);
        $recorder = new CheckRecorder($profile->directory->rules, $result, $this->debug ? $this->logger : null);

        $tree = (new StructureMatcher())->match($profile->root, $message);
        if ($this->debug) {
            $this->logPlaces($tree);
        }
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

        $this->logOutcome($result, (hrtime(true) - $start) / 1e6);

        return new ValidationOutcome($result, $profiled);
    }

    /**
     * Log the beginning of a validation: the message and the profile chosen.
     */
    private function logBeginning(Message $message, MessageProfile $profile): void
    {
        $type = $message->getMessageCode() . '^' . $message->getTriggerEvent();
        $this->logger->info(
            sprintf(
                'Validation of %s (HL7 %s) against %s, message profile %s',
                $type,
                $message->getVersionId(),
                $profile->directory->path,
                $profile->name
            ),
            [
                'messageType'    => $type,
                'version'        => $message->getVersionId(),
                'profile'        => $profile->directory->path,
                'messageProfile' => $profile->name,
                'structure'      => $profile->structure,
            ]
        );
    }

    /**
     * Log the place of each segment in the profile, or why it has none.
     */
    private function logPlaces(GroupOccurrence $tree): void
    {
        foreach ($tree->segments() as $item) {
            $name = $item->segment->getName();
            $context = ['segment' => $item->position, 'name' => $name, 'path' => $item->path];

            if ($item instanceof SegmentOccurrence) {
                $this->logger->debug("Segment {$item->position} $name placed at {$item->path}", $context);
                continue;
            }

            $where = $item->path === '' ? 'the root' : $item->path;
            $this->logger->debug(
                $item->reason === UnplacedReason::NotDefined
                    ? "Segment {$item->position} $name not placed: not defined in the message structure, met in $where"
                    : "Segment {$item->position} $name not placed: not expected, met in $where"
                        . ($item->nearest === null ? '' : ", judged against the definition of {$item->nearest->name}"),
                $context + ['reason' => $item->reason->value]
            );
        }
    }

    /**
     * Log the outcome of a validation.
     *
     * @param float $milliseconds Duration of the validation.
     */
    private function logOutcome(ValidationResult $result, float $milliseconds): void
    {
        $counts = [Severity::Error->value => 0, Severity::Warning->value => 0, Severity::Info->value => 0];
        foreach ($result->getFindings() as $finding) {
            $counts[$finding->severity->value]++;
        }

        $this->logger->info(
            sprintf(
                'Validation done in %.1f ms: %d checks, %d Errors, %d Warnings, %d Infos: %s',
                $milliseconds,
                count($result->getChecks()),
                $counts[Severity::Error->value],
                $counts[Severity::Warning->value],
                $counts[Severity::Info->value],
                $result->isValid() ? 'valid' : 'invalid'
            ),
            [
                'milliseconds' => $milliseconds,
                'checks'       => count($result->getChecks()),
                'errors'       => $counts[Severity::Error->value],
                'warnings'     => $counts[Severity::Warning->value],
                'infos'        => $counts[Severity::Info->value],
                'valid'        => $result->isValid(),
            ]
        );
    }
}
