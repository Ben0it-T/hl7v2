# Derived profiles

A derived profile restricts a base profile (for example HL7 2.5) for a specification or a site: usage and cardinality of segments, fields and components, tables, lengths, Z segments. It is described by hand-maintained sources in `schemas/json-<version>-<name>/`; `05-derive-schemas.php` applies them to the base schema, `06-create-json-profile.php` compiles the profile.

## Create a derived profile

1. Create `schemas/json-2.5-MYSITE/` with these sources (all required):

   | File | Minimal content |
   |---|---|
   | `profile.json` | `{ "name": "My site 1.0", "hl7Version": "2.5", "base": "json-2.5" }` |
   | `messageType.json` | The messages of the profile: `{ "ADT": { "A01": "ADT-A01-ADT_A01" } }` |
   | `eventDesc.json` | Their labels, same messages: `{ "ADT": { "A01": "Admit/visit notification" } }` |
   | `hl7tables.json` | A copy of the base one, then adapted |
   | `constraints.json` | `{ "documents": { "SITE": "My site interface specification 1.0" } }`, then the constraints |
   | `extensions.json` | `{ "source": "SITE", "segments": {}, "fields": {} }` |
   | `deviations.json` | `{ "deviations": [] }` |

2. Write the constraints (below), then derive the schema and compile the profile, from `scripts/`:

   ```bash
   php 05-derive-schemas.php --base-dir=../schemas/json-2.5 --profile-dir=../schemas/json-2.5-MYSITE
   php 06-create-json-profile.php --schema-dir=../schemas/json-2.5-MYSITE --profile-dir=../profiles/json-2.5-MYSITE
   ```

   05 stops without writing anything on the first invalid entry, giving the file and the JSON path of the entry. 07 produces the XML profiles if needed (see [README.md](README.md)).

3. Copy `profiles/json-2.5/rules.json` to `profiles/json-2.5-MYSITE/` and adapt it (severities, closed tables: see [profiles/README.md](../profiles/README.md#rulesjson)). The validator requires it; 06 keeps it when it runs again.

4. Validate against the profile: `$hl7->validate('profiles/json-2.5-MYSITE')`.

## Common rules

- **Vocabulary**: `usage`, `minOccurs`, `maxOccurs` (`"unbounded"` for no limit), `Table` (`HL7xxxx`, or `""` to remove the table), `maxLength`. Every value is a string. Any entry may have a `comment`, never copied to the profile.
- **Source**: a code of `documents`, a space and a section (`"SITE 3.2"`). Required on every usage and cardinality, and on an entry that changes `Table` or `maxLength`. It is copied to the profile, on the changed element.
- **Usage and cardinality** are always given together and must agree: R `[≥1..≥1]`; RE, O, CE `[0..≥1]`; C `[0 or 1..≥1]`, the minimum applying only when the condition is true (conditions are not evaluated by the validator yet); X `[0..0]`.

## `constraints.json`

| Key | Applies to | Content |
|---|---|---|
| `documents` | | Code → label of each document cited by a `source` (required) |
| `dataTypes` | every message | `CX`: usage and cardinality of its `components`; `CX.1`: `Table`, `maxLength` |
| `segments` | every message | Usage and cardinality of the `fields` of a segment |
| `fields` | every message | `Table`, `maxLength` of a field |
| `groups` | | Named lists of segments to insert: `source`, `elements` (`segment`, `usage`, `minOccurs`, `maxOccurs`) |
| `rules` | listed messages | `messages` and `fields`: the same field definitions for several messages |
| `messages` | one message | `ADT^A01`: `structure` (operations), `fields`, `comment` |

```json
{
    "documents": { "SITE": "My site interface specification 1.0" },
    "dataTypes": {
        "CX": { "components": { "CX.4": { "usage": "R", "minOccurs": "1", "maxOccurs": "1", "source": "SITE 2.1" } } },
        "CX.1": { "maxLength": "20", "source": "SITE 2.1" }
    },
    "segments": {
        "PID": { "fields": { "PID.8": { "usage": "R", "minOccurs": "1", "maxOccurs": "1", "source": "SITE 3.2" } } }
    },
    "fields": { "PID.8": { "Table": "HL70001", "source": "SITE 3.2" } },
    "messages": {
        "ADT^A01": {
            "structure": [
                { "update": "ADT_A01/PD1", "usage": "X", "minOccurs": "0", "maxOccurs": "0", "source": "SITE 4.1" }
            ],
            "fields": {
                "PV1": {
                    "default": { "usage": "X", "minOccurs": "0", "maxOccurs": "0", "source": "SITE 4.3" },
                    "except": ["PV1.2", "PV1.3"]
                }
            }
        }
    }
}
```

**Structure operations**, applied in order, on paths from the root (`ADT_A01/PROCEDURE/PR1`; an index from 1 among elements of the same name, `ADT_A01/ROL[2]` for the ROL after PV2; a path must select exactly one element):

- `update`: usage and cardinality of an element;
- `insert` a group of `groups` right `after` an element (`only` keeps some of its segments);
- `remove` an element;
- `replace` the whole structure (`with`, in the format of the `structures/` files).

**Fields of a message** (`messages`, `rules`) use the vocabulary of `segments`. `default` applies to every field of the segment except those of `except`; a field's own definition wins. A field is defined at most once per message.

## `extensions.json`

New segments (Z segments) and their fields, absent from the base schema:

```json
{
    "source": "SITE",
    "segments": {
        "ZPI": { "fields": [ { "field": "ZPI.1", "usage": "O", "minOccurs": "0", "maxOccurs": "1" } ], "LongName": "Site patient information", "Chapter": "5.1" }
    },
    "fields": {
        "ZPI.1": { "Item": "", "Type": "ST", "Table": "", "maxLength": "20", "LongName": "Badge number", "Chapter": "5.1.1" }
    }
}
```

A field needs all six keys (`""` when there is no value). A Z segment is then placed in the message structures by `insert`:

```json
"groups": { "zpi": { "source": "SITE 5.1", "elements": [ { "segment": "ZPI", "usage": "O", "minOccurs": "0", "maxOccurs": "1" } ] } },
"messages": { "ADT^A01": { "structure": [ { "insert": "zpi", "after": "ADT_A01/PID" } ] } }
```

## `deviations.json`

A derived profile restricts its base. When the specification adds a standard segment to a message structure that lacks it (by `insert`), the addition is declared as an accepted deviation, so that it is documented: `messages`, `path` (in the derived structure), `kind` (`segmentAdded`), `source`, `comment`. 05 checks each entry; it does not look for undeclared additions.
