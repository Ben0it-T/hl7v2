# HL7v2

PHP library to parse, validate, compare and serialize HL7 v2.x messages.

## Features

- Parse HL7 v2.x messages
- Validate messages against HL7 profiles (HL7 2.3 to 2.5, IHE PAM France)
- Support HL7 standard and custom tables
- Compare two HL7 messages
- Ignore selected fields, repetitions, components or sub-components during comparison
- Export messages to HL7 text format
- Export messages to structural XML
- Export messages to datatype-aware XML
- Report findings with a severity (Error, Warning, Info) and the location of the element
- Expose validation reports and profiled messages

## Usage

```
MSH|^~\&|SendingApp|SendingFacility|ReceivingApp|ReceivingFacility|20240524103000||ADT^A31^ADT_A05|12345|D|2.5^FRA^2.11||||||8859/15|FR||2.11^IHE_FRANCE-2.11-PAM
EVN||20240524103000
PID|1||123456789^^^AssigningAuthority^PI~170017510112313^^^ASIP-SANTE-INS-NIR&1.2.250.1.213.1.4.10&ISO^INS||Lastname^Firstname^^^^^D~Lastname^Firstname^Firstname^^^^L||19700101|M|||3 avenue Montaigne^1er étage^PARIS 08^^75008^FRA^H^^FRANCE^^^^20230101^20260101~^^PARIS 01^75101^75001^FRA^BDL^^75101||^PRN^PH^^^^^^^^^0102030405~^PRN^CP^^^^^^^^^0602030405~^WPN^FX^^^^^^^^^0302030405~^NET^Internet^mail.address@domaine.net~^WPN^PH^^^^^^^^^0202030405||FR|M|||||||PARIS 01|Y|1|FRA||||N||PROV~FICT
PD1||U||||||||||N
PV1||N
```

### Parse a message

```php
use HL7v2\HL7Message;

$hl7 = new HL7Message();

$hl7->parse($raw);
```

Parsed message object model:

```
Message
 └─ Segment
     └─ Field
         └─ FieldRepeat
             └─ Component
                 └─ SubComponent
```

Access parsed message information:

```php
$message = $hl7->getMessage();

echo $message->getMessageCode();    // ADT
echo $message->getTriggerEvent();   // A31
echo $message->getStructure();      // ADT_A05
echo $message->getVersionId();      // 2.5

echo $message
    ->getSegment(0)
    ->getField(9)
    ->getRepeat(0)
    ->getComponent(3)
    ->getSubComponent(1)
    ->getValue();   // ADT_A05
```

The message is converted to UTF-8 based on MSH-18 (UTF-8 is assumed when MSH-18 is empty). The `toHl7()` method returns the message in the encoding it was received in.

When the incoming message is already a UTF-8 string, for example from a web form or a JSON request, specify it explicitly regardless of the value declared in MSH-18 to avoid double encoding:

```php
use HL7v2\Parser\InputEncoding;

$hl7->parse($_POST['message'], InputEncoding::Utf8);
```

Parsing issues (unknown character set, invalid bytes) do not stop parsing. They are returned by `$hl7->getMessage()->getParseIssues()`, each with its message and, when it concerns an element, its location (for example `MSH-18`). The validation reports them as findings of severity Error.

### Validate a message

Validate one message (for example a web request). With the directory of the profiles, the profile of the version of the message (MSH-12) is used:

```php
$result = $hl7->validate(__DIR__ . '/profiles');
```

With a profile directory, the message is validated against that profile:

```php
$result = $hl7->validate(__DIR__ . '/profiles/json-2.5-IHEPAMFR');
```

Validate a batch of messages: open the profile once and reuse it.

```php
use HL7v2\Profile\ProfileDirectory;

$profile = ProfileDirectory::open(__DIR__ . '/profiles/json-2.5');

foreach ($messages as $rawMessage) {
    $hl7->parse($rawMessage);
    $result = $hl7->validateWithProfile($profile);
}
```

In the profile, the message profile is chosen by the message type (MSH-9).

### Profiles

`profiles/` holds one profile directory per HL7 version or derived profile: `json-2.3`, `json-2.3.1`, `json-2.4`, `json-2.5` and `json-2.5-IHEPAMFR` (IHE PAM France). The profiles are generated from the HL7 schemas by the scripts of `scripts/` (see [scripts/README.md](scripts/README.md)); their format is described in [profiles/README.md](profiles/README.md). The XML profiles (`xml-<v>`) are produced by the same scripts and are not versioned.

### Read the validation result

The message is valid when the validation gives no finding of severity Error: Warnings and Infos keep it valid.

```php
if (!$result->isValid()) {
    echo $result->getErrorCount();
}
```

Each finding gives its severity, its type, its message and its positions:

```php
foreach ($hl7->getFindings() as $finding) {
    printf(
        "%s %s %s: %s\n",
        $finding->severity->value,
        $finding->type->value,
        $finding->location?->toShortString() ?? $finding->profilePath,
        $finding->message
    );
}
```

```
Warning zSegmentNotDefined ZZA: Segment 'ZZA' is not defined in the message structure.
Error requiredAbsent PV1: Segment 'PV1' is required (R, [1..1]).
Error tableHL7 PID-3[2].5: Component 'Identifier Type Code' (CX.5) value (QQ) not in table 0203 (HL7 table).
Error requiredAbsent PID-5: Field 'Patient Name' (PID.5) is required.
Warning tableUser PID-8: Field 'Administrative Sex' (PID.8) value (Z) not in table 0001 (User table).
```

The positions of a finding:

- `location`: the element in the message, counted from 1 (`PID-3[2].5`: component 5 of the second repetition of PID-3; `NK1[2]-3`: field 3 of the second NK1); null for a group, or for a segment absent from the message;
- `profilePath`: the place in the message profile (`PATIENT_RESULT[1]/ORDER_OBSERVATION[2]/OBR[1]`);
- `segment`: the position of the segment in the message, counted from 1.

The severity of each finding type is set by the profile, in its `rules.json` (see [profiles/README.md](profiles/README.md#rulesjson)): for example, a value outside a User table is a Warning, a value outside an HL7 table an Error.

The validation also gives every check made, passed or failed, each with the finding it gave (null when it gave none). The checks that gave an Error:

```php
foreach ($result->getChecks() as $recorded) {
    if ($recorded->finding?->isError()) {
        printf("%s: %s\n", $recorded->check->type, $recorded->check->description);
    }
}
```

```
Required element: Segment 'PV1' is required (R, [1..1]).
Table: Component 'Identifier Type Code' (CX.5) value (QQ) not in table 0203 (HL7 table).
Required element: Field 'Patient Name' (PID.5) is required.
```

### Read the profiled message

The validation also gives the profiled message: the message in the structure of its profile, down to the sub-components, each element with its definition, its value and the checks made on it.

```php
use HL7v2\Model\Location;

$tree = $hl7->getProfiledTree();

$component = $tree->elementAt(Location::parse('PID-3[2].5'));
echo $component->definition->longName; // Identifier Type Code
echo $component->raw;                  // QQ
foreach ($component->findings() as $finding) {
    echo $finding->message;            // Component 'Identifier Type Code' (CX.5) value (QQ) not in table 0203 (HL7 table).
}
```

The tree:

```
ProfiledMessage
 ├─ root                    the group occurrences and segment occurrences of the message
 │                          (GroupOccurrence, SegmentOccurrence, UnplacedSegment)
 │                          root->segments(): the segments, in message order
 ├─ childrenOf($group)      ChildNode: each child node of the profile in a group occurrence,
 │                          present or not, with its occurrences
 └─ fieldsOf($segment)      FieldElement: definition (field), data type, value
     └─ repetitions         RepetitionElement: value, raw
         └─ components      ComponentElement: definition, data type, value, raw
             └─ subComponents   SubComponentElement: definition, value, raw
```

Each element holds its own checks (`checks()`) and findings (`findings()`), not those of its children: the finding on PID-3[2].5 is on that component, not on PID-3 nor on PID. The checks of a group or a segment occurrence are read with `$tree->checksOf($occurrence)` and `$tree->findingsOf($occurrence)`; the checks of a child node as a whole (usage of an absent node, required node absent, count of its occurrences) with `childrenOf()`:

```php
foreach ($tree->childrenOf($tree->root) as $child) {
    if (!$child->isPresent()) {
        foreach ($child->findings() as $finding) {
            echo "{$child->path}: {$finding->message}\n";
        }
    }
}
```

```
PV1: Segment 'PV1' is required (R, [1..1]).
```

The segments without place (not expected, not defined) are not child nodes: they are read in the items of their group occurrence (`$occurrence->items`), at their place in the message. The value of a field is judged on each of its repetitions: the finding on the value of PID-8 is on `PID-8[1]`, the location `Location::parse('PID-8')` gives.

### Compare two messages

```php
$hl7a = new HL7Message();
$hl7a->parse($rawA);

$hl7b = new HL7Message();
$hl7b->parse($rawB);

$result = $hl7a->compare($hl7b);

if ($result->isIdentical()) {
    echo 'Messages are identical';
}
```

Ignore selected segments, fields, repetitions, components or sub-components:

```php
$result = $hl7a->compare(
    $hl7b,
    [
        'MSH-7',
        'MSH-10',
        'PID-3.4.1',
    ]
);
```

Comparison returns a ComparisonResult object containing all detected differences, in message order.

```php
foreach ($result->getDifferences() as $difference) {
    printf(
        "%s [%s] left='%s' right='%s'\n",
        $difference->getPath(),           // PID[1]-5[1].2.1
        $difference->getType()->name,     // CHANGED
        $difference->getLeft(),
        $difference->getRight()
    );
}
```

Positions are counted from 1, and a segment is ranked among the segments of the same name (`NK1[2]` is the second NK1, whatever comes before it). `getPath()` returns the long form (`PID[1]-5[1].2.1`); `getLocation()->toShortString()` the short form (`PID-5.2.1`).

Difference types:

| Type            | Meaning                                                  |
| --------------- | -------------------------------------------------------- |
| `ADDED`         | value present in the right message only                  |
| `REMOVED`       | value present in the left message only                   |
| `CHANGED`       | different values                                         |
| `MOVED`         | segment at another place in the right message            |
| `EMPTY_ADDED`   | empty element present in the right message only (form)   |
| `EMPTY_REMOVED` | empty element present in the left message only (form)    |

Raw values are compared. An empty element and an absent one carry the same data, so they only give a form difference (for example trailing empty fields: `PID|1||` and `PID|1`); the explicit null `""` is a value.
`isIdentical()` is true when there is no difference at all; `getDataDifferences()` returns the data differences only.

#### Order of the segments

The place of a segment says what it is about: a role after PID concerns the patient, after PV1 the visit; a note concerns the segment before it. The segments of both messages are therefore associated in message order, like the lines of a diff, keeping the most data in common:

- a segment inserted or deleted is reported as added or removed, and the following ones keep their counterpart;
- a segment with the same values at another place is reported as `MOVED`;
- a segment both moved and changed is reported as removed and added: another note under another observation is another note. Only a segment alone of its name in both messages (PID, PV1), other than NTE, ROL and CTD, is reported as moved and changed.

When two segments are swapped, only one of them is reported: the NTE, ROL or CTD, else the one with less data.

A `MOVED` difference is located on the segment, without values. `getPreviousLeft()` and `getPreviousRight()` give the segment just before it in each message:

```php
use HL7v2\Comparator\DifferenceType;

foreach ($result->getDifferences() as $difference) {
    if ($difference->getType() === DifferenceType::MOVED) {
        echo "{$difference->getPath()}: after {$difference->getPreviousLeft()}, then after {$difference->getPreviousRight()}\n";
    }
}
```

```
NTE[1]: after OBR[1], then after OBR[2]
```

After an insertion, the same segment has another rank in each message. `getLeftLocation()` and `getRightLocation()` give both locations (null when the element is absent); `getLocation()` and `getPath()` give the left one, or the right one for an element absent from the left message.

#### Limitations

- Two messages with different encoding characters (MSH-2) may show differences on values that are identical once decoded.
- The work spent on associating the segments is limited for each comparison. In very large messages with more than about 1,400 changed segments in a row, or several long series of them, those beyond the limit are associated by name and rank: every difference is still reported, but a segment may be compared with another one than its best counterpart.

### Ignore rule syntax

Indexes start at 1; a missing index or `*` means every index. An index `0` is refused.
A segment rank (`NK1[2]`) is the one of `getLocation()`: in the left message, or in the right one for an element absent from the left message.
A rule without segment rank is applied before the segments are associated: with `OBX-1`, renumbered results are still recognised. An invalid rule throws an `InvalidArgumentException`.

| Rule              | Description                                                      |
| ----------------- | ---------------------------------------------------------------- |
| `NK1`             | Ignore every NK1 segment                                         |
| `NK1[2]`          | Ignore the second NK1 segment                                    |
| `MSH-7`           | Ignore field MSH-7                                               |
| `PID-3`           | Ignore field PID-3 and all repetitions/components/sub-components |
| `PID-3.4`         | Ignore component PID-3.4 and all sub-components                  |
| `PID-3.4.1`       | Ignore sub-component PID-3.4.1                                   |
| `PID[*]-3[*].4`   | Ignore component PID-3.4 in every PID segment and repetition     |
| `PID[1]-3[2].4.1` | Ignore sub-component PID-3.4.1 of the second repetition of PID-3 in the first PID segment |

### Serialize to structural XML

```php
echo $hl7->toStructuralXml();
```

Example:

```xml
<PID>
    <PID.5>
        <PID.5.1>Lastname</PID.5.1>
        <PID.5.2>Firstname</PID.5.2>
        <PID.5.3>Firstname</PID.5.3>
        <PID.5.7>L</PID.5.7>
    </PID.5>
</PID>

```

The structural XML mirrors the physical HL7 structure:

```
Segment
 └─ Field
     └─ Component
         └─ SubComponent
```

### Serialize to datatype-aware XML

The message must be validated first.

```php
$hl7->validate(__DIR__ . '/profiles');

echo $hl7->toDatatypeXml();
```

Example:

```xml
<PID.5>
    <XPN.1>
        <FN.1>Lastname</FN.1>
    </XPN.1>
    <XPN.2>Firstname</XPN.2>
    <XPN.3>Firstname</XPN.3>
    <XPN.7>L</XPN.7>
</PID.5>
```

The datatype-aware XML uses HL7 datatypes from the profile and preserves segment groups.

The XML follows the profile used for validation, **even when it does not conform to the HL7 XSD** of the version:

- the groups are those of the profile: an A47 validated against IHE PAM France has the `ADT_A30.PATIENT` group of IHE (IHE ITI TF-2 3.30.6.5.2), which the HL7 2.5 XSD does not have; validated against HL7 2.5, it has none:

  ```
  IHE PAM France                HL7 2.5
  <ADT_A30>                     <ADT_A30>
    <MSH> <EVN>                   <MSH> <EVN>
    <ADT_A30.PATIENT>             <PID>
      <PID> <MRG>                 <MRG>
    </ADT_A30.PATIENT>          </ADT_A30>
  </ADT_A30>
  ```

- a segment without place (not expected, or not defined, such as a Z segment) is exported where the message has it;
- an element beyond its definition is named after its position: a field `PID.40`, a component or sub-component `UNKNOWN.11`; the fields of a not defined segment are named `ZZA.1`, `ZZA.2`.

The segments without place and the elements beyond their definition each have their finding in the validation result (`segmentNotExpected`, `segmentNotDefined`, `zSegmentNotDefined`, `elementInExcess`); a group of the profile has none.

The XML can also be built from the profiled message:

```php
use HL7v2\Serializer\HL7DatatypeXmlSerializer;

$xml = (new HL7DatatypeXmlSerializer())->serializeTree($hl7->getProfiledTree());
```

### Log the validation

The validation can write a log to a PSR-3 logger (Monolog, for example). The log tells how the validation went; the TestReport (`getChecks()`) tells what was checked.

```php
use HL7v2\Log\LoggerFactory;

$logger = LoggerFactory::createFileLogger(__DIR__ . '/validation.log');

$hl7 = new HL7Message($logger);
$hl7->parse($rawMessage);
$hl7->validate(__DIR__ . '/profiles');
```

With a logger, each validation logs its beginning (message, version, profile and message profile chosen) and its outcome, at the info level:

```
[2026-11-29 08:31:30] INFO: Validation of ADT^A01 (HL7 2.5) against /path/to/profiles/json-2.5, message profile ADT-A01-ADT_A01
[2026-11-29 08:31:30] INFO: Validation done in 7.5 ms: 231 checks, 3 Errors, 2 Warnings, 7 Infos: invalid
```

In debug mode, it also logs the place of each segment in the profile (or why it has none), then each check, at the debug level:

```php
$hl7->setDebug(true);
```

```
[2026-11-29 08:31:30] DEBUG: Segment 3 PID placed at PID[1]
[2026-11-29 08:31:30] DEBUG: Segment 4 ZZA not placed: not defined in the message structure, met in the root
[2026-11-29 08:31:30] DEBUG: Check Usage MSH passed: Segment 'MSH' usage is R.
[2026-11-29 08:31:30] DEBUG: Check Required element PV1 failed (Error requiredAbsent): Segment 'PV1' is required (R, [1..1]).
[2026-11-29 08:31:30] DEBUG: Check Table PID-3[2].5 failed (Error tableHL7): Component 'Identifier Type Code' (CX.5) value (QQ) not in table 0203 (HL7 table).
```

Each line is written in full and carries a PSR-3 context (`errors`, `warnings`, `valid`, `segment`, `path`, `severity`...), for a structured handler. Without a logger, nothing is logged.

### Error handling

Methods may throw `HL7Exception` when:

- parsing invalid HL7 content
- validating before parsing a message
- validating a message that the profile does not support (`Message type OML^O21 is not supported.`)
- comparing messages before parsing them
- exporting a message that has not been parsed
- exporting datatype-aware XML before validation
- loading invalid profile definitions
