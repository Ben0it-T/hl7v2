<?php
declare(strict_types=1);

namespace HL7v2\Validation\Element;

use HL7v2\Model\Segment;
use HL7v2\Profile\Definition\DataTypeDefinition;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Value\Presence;

/**
 * The data type a varies field takes, named by another field of its segment:
 * OBX-5 the data type of OBX-2 (HL7 v2.5 section 7.4.2.5, "An observation
 * value is always represented as the data type specified in OBX-2"; the same
 * in v2.3 to v2.4).
 */
final readonly class VariesType
{
    /**
     * Varies fields, by segment and position: the position of the field that
     * names their data type.
     *
     * @var array<string, array<int, int>>
     */
    private const TYPE_FIELDS = ['OBX' => [5 => 2]];

    /**
     * @param int|null $typeField Position of the field that names the data
     *        type; null when no field gives it.
     * @param string $name Data type named by that field; empty when it is empty.
     * @param DataTypeDefinition|null $type The data type; null when
     *        undetermined (no field gives it, the field is empty, or its
     *        value is not a data type of the profile directory).
     */
    public function __construct(
        public ?int $typeField,
        public string $name,
        public ?DataTypeDefinition $type
    ) {
        //
    }

    /**
     * Resolve the data type of a varies field of a segment.
     *
     * @param Segment $segment
     * @param int $position Position of the varies field (1-based).
     * @param ProfileDirectory $directory Data types of the profile.
     *
     * @return self
     */
    public static function of(Segment $segment, int $position, ProfileDirectory $directory): self
    {
        $typeField = self::TYPE_FIELDS[$segment->getName()][$position] ?? null;
        if ($typeField === null) {
            return new self(null, '', null);
        }

        $typeRepeat = $segment->getField($typeField)?->getRepeat(0);
        $name = $typeRepeat !== null && Presence::ofRepeat($typeRepeat) === Presence::Valued
            ? $typeRepeat->getComponent(1)?->getSubComponent(1)?->getDecodedValue() ?? ''
            : '';

        return new self(
            $typeField,
            $name,
            $name === '' || $name === 'varies' ? null : $directory->dataType($name)
        );
    }
}
