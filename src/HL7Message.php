<?php
declare(strict_types=1);

namespace HL7v2;

use HL7v2\Exception\HL7Exception;
use HL7v2\Comparator\ComparisonResult;
use HL7v2\Comparator\HL7Comparator;
use HL7v2\Model\Message;
use HL7v2\Parser\HL7Parser;
use HL7v2\Parser\InputEncoding;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Serializer\HL7DatatypeXmlSerializer;
use HL7v2\Serializer\HL7StringSerializer;
use HL7v2\Serializer\HL7StructuralXmlSerializer;
use HL7v2\Validation\Finding;
use HL7v2\Validation\MessageValidator;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\ValidationArrays;
use HL7v2\Validation\ValidationResult;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class HL7Message
{
    private ?Message $message = null;
    private HL7Parser $parser;
    private HL7Comparator $comparator;
    private ?ValidationResult $validationResult = null;

    /**
     * Profiled message representation.
     * Legacy equivalent of msgData.
     *
     * @var array<string, mixed>
     */
    private array $profiledMessage = [];

    /**
     * Profiled message of the last validation, as a typed tree (null
     * before validation).
     */
    private ?ProfiledMessage $profiledTree = null;

    /**
     * Message structure resolved by the profile at validation (empty
     * before validation).
     */
    private string $structure = '';

    private bool $debug = false;

    /**
     * @param LoggerInterface|null $logger Receives the log of each validation:
     *        its beginning and its outcome (info); in debug mode, the place of
     *        each segment and each check too (debug). None by default.
     */
    public function __construct(
        private readonly ?LoggerInterface $logger = null
    ) {
        $this->parser = new HL7Parser();
        $this->comparator = new HL7Comparator();
    }

    /**
     * Enable or disable debug logging: the place of each segment in the
     * profile, and each check, logged at the debug level.
     *
     * @param bool $debug
     */
    public function setDebug(bool $debug): void
    {
        $this->debug = $debug;
    }

    /**
     * Parse HL7 message string.
     *
     * Any previously parsed message, validation result and profiled
     * message are discarded before parsing, even if parsing fails.
     * Validate the message again to obtain a new validation result.
     *
     * @param string $rawMessage
     * @param InputEncoding $inputEncoding Encoding of $rawMessage:
     *          InputEncoding::Msh18 (default) for bytes as transmitted
     *          InputEncoding::Utf8 for a string already in UTF-8 (web form, JSON).
     *
     * @throws HL7Exception If the message cannot be parsed.
     */
    public function parse(string $rawMessage, InputEncoding $inputEncoding = InputEncoding::Msh18): void
    {
        $this->message          = null;
        $this->profiledMessage  = [];
        $this->profiledTree     = null;
        $this->validationResult = null;
        $this->message = $this->parser->parse($rawMessage, $inputEncoding);
        $this->structure        = '';
    }

    /**
     * Validate the parsed message, opening the profile on each call
     * (one message, for example a web request).
     *
     * @param string $profilePath Either the directory of the profiles
     *          (profiles/, which holds json-2.3 to json-2.5): the profile of
     *          the version of the message (MSH-12) is used;
     *          or a profile directory (profiles/json-2.5-IHEPAMFR, which
     *          holds profile.json): the message is validated against it.
     *          In the profile, the message profile is chosen by MSH-9.
     *
     * @return ValidationResult
     *
     * @throws HL7Exception If no message has been parsed, if the version of
     *                      the message has no profile, if the profile cannot
     *                      be read, or if the message is unknown to it.
     */
    public function validate(string $profilePath): ValidationResult
    {
        $message = $this->parsedMessage();
        $profilePath = rtrim($profilePath, '/');

        if (!is_file("$profilePath/profile.json")) {
            $version = $message->getVersionId();
            if (!is_dir("$profilePath/json-$version")) {
                throw new HL7Exception(sprintf('HL7 version %s is not supported.', $version));
            }
            $profilePath .= "/json-$version";
        }

        return $this->validateWithProfile(ProfileDirectory::open($profilePath));
    }

    /**
     * Validate the parsed message against a profile already opened
     * (a batch opens the profile once and reuses it). In the profile, the
     * message profile is chosen by MSH-9.
     *
     * Example:
     *     $profile = ProfileDirectory::open('profiles/json-2.5');
     *     foreach ($messages as $raw) {
     *         $hl7->parse($raw);
     *         $result = $hl7->validateWithProfile($profile);
     *     }
     *
     * @param ProfileDirectory $profile A profile (2.5, IHE PAM FR...) already opened.
     *
     * @return ValidationResult
     *
     * @throws HL7Exception If no message has been parsed, or if the message
     *                      is unknown to the profile.
     */
    public function validateWithProfile(ProfileDirectory $profile): ValidationResult
    {
        $message = $this->parsedMessage();

        $messageProfile = $profile->messageProfile(
            $message->getMessageCode(),
            $message->getTriggerEvent(),
            $message->getStructure()
        );

        $outcome = (new MessageValidator($this->logger ?? new NullLogger(), $this->debug))->validate($message, $messageProfile);
        $arrays = new ValidationArrays($outcome->profiledMessage, $messageProfile);
        foreach ($arrays->validationReport() as $entry) {
            $outcome->result->addValidationReport($entry);
        }

        $this->validationResult = $outcome->result;
        $this->profiledMessage = $arrays->profiledMessage();
        $this->profiledTree = $outcome->profiledMessage;
        $this->structure = $messageProfile->structure;

        return $this->validationResult;
    }

    /**
     * Compare this HL7 message with another HL7 message.
     *
     * @param HL7Message $other
     * @param string[] $ignoreRules
     *
     * @return ComparisonResult
     *
     * @throws HL7Exception If one of the messages has not been parsed.
     */
    public function compare(HL7Message $other, array $ignoreRules = []): ComparisonResult
    {
        if ($this->message === null) {
            throw new HL7Exception(
                'Current message has not been parsed.'
            );
        }

        $otherMessage = $other->getMessage();

        if ($otherMessage === null) {
            throw new HL7Exception(
                'Other message has not been parsed.'
            );
        }

        return $this->comparator->compare($this->message, $otherMessage, $ignoreRules);
    }

    /**
     * Convert parsed message to structural XML.
     *
     * @param bool $includeNamespace
     *
     * @return string
     *
     * @throws HL7Exception If no message has been parsed.
     */
    public function toStructuralXml(bool $includeNamespace = true): string
    {
        if ($this->message === null) {
            throw new HL7Exception(
                'No message parsed.'
            );
        }

        $serializer = new HL7StructuralXmlSerializer();

        return $serializer->serialize($this->message, $includeNamespace, $this->structure);
    }

    /**
     * Convert profiled message to HL7 datatype-aware XML representation.
     *
     * @param bool $includeNamespace Export HL7 XML namespace.
     *
     * @return string
     *
     * @throws HL7Exception If the message has not been validated.
     */
    public function toDatatypeXml(bool $includeNamespace = true): string
    {
        return (new HL7DatatypeXmlSerializer())->serializeTree($this->getProfiledTree(), $includeNamespace);
    }

    /**
     * Convert parsed message to HL7 string representation, in the encoding
     * of the received message.
     *
     * @return string
     *
     * @throws HL7Exception If no message has been parsed.
     */
    public function toHl7(): string
    {
        if ($this->message === null) {
            throw new HL7Exception(
                'No message parsed.'
            );
        }

        $serializer = new HL7StringSerializer();
        $hl7 = $serializer->serialize($this->message);
        $encoding = $this->message->getSourceEncoding();

        // Restore the encoding of the received message.
        return $encoding === 'UTF-8' ? $hl7 : mb_convert_encoding($hl7, $encoding, 'UTF-8');
    }

    /**
     * Alias of toHl7().
     *
     * @return string
     *
     * @throws HL7Exception If no message has been parsed.
     */
    public function toString(): string
    {
        return $this->toHl7();
    }

    /**
     * Get the parsed message.
     *
     * @return Message
     *
     * @throws HL7Exception If no message has been parsed.
     */
    private function parsedMessage(): Message
    {
        return $this->message ?? throw new HL7Exception('No message parsed.');
    }

    /**
     * Get message
     *
     * @return Message|null
     */
    public function getMessage(): ?Message
    {
        return $this->message;
    }

    /**
     * Get profiled message representation, as an array (the legacy msgData).
     *
     * @deprecated Use getProfiledTree(): the same Profiled message, as a
     *             typed tree, each element with its checks and findings.
     *
     * @return array<string, mixed>
     */
    public function getProfiledMessage(): array
    {
        return $this->profiledMessage;
    }

    /**
     * Get the Profiled message of the last validation, as a typed tree: the
     * group and segment occurrences of the message in the structure of its
     * profile, and under each segment its fields, repetitions, components
     * and sub-components, each with its definition, its value and the
     * checks made on it (with their findings). Each element holds its own
     * checks, not those of its children.
     *
     * @return ProfiledMessage
     *
     * @throws HL7Exception If the message has not been validated.
     */
    public function getProfiledTree(): ProfiledMessage
    {
        return $this->profiledTree ?? throw new HL7Exception(
            'No profiled message available. Validate the message first.'
        );
    }

    /**
     * Get validation result.
     *
     * @return ValidationResult|null
     */
    public function getValidationResult(): ?ValidationResult
    {
        return $this->validationResult;
    }

    /**
     * Get the findings of the last validation, in validation order.
     *
     * @return list<Finding>
     *
     * @throws HL7Exception If the message has not been validated.
     */
    public function getFindings(): array
    {
        if ($this->validationResult === null) {
            throw new HL7Exception(
                'No validation result available. Validate the message first.'
            );
        }

        return $this->validationResult->getFindings();
    }

}
