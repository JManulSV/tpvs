# AI Design

## 1. Objective

Use a vision model to interpret supplier images and extract the information required to build a `Record` and its `RecordDetail` rows.

Core principle:

> AI proposes. The backend validates. The person confirms.

AI is never the final authority for financial data.

## 2. AI Responsibilities

The AI is responsible for:
- reading the image;
- identifying the company from the header line (`<number> | <company> | <date>`);
- extracting the header `document_number` and `completion_date` (SPEC 27);
- extracting `year` and `week`;
- extracting `week_start_date` and `week_end_date` when visible;
- identifying multiple movements within one image;
- extracting `affiliation` and `bank` for each movement;
- extracting `income`;
- extracting the global `commission_percentage` from the `Comision N%` summary label;
- extracting source totals when visible;
- indicating missing or doubtful information;
- preserving the visual order of the movements;
- returning structured JSON.

The AI does not:
- confirm records;
- calculate official values;
- decide whether a commission is correct;
- decide what enters reports;
- modify the database directly;
- generate the official Excel;
- generate the official Word document.

## 3. Input Contract

The AI receives:
- one image;
- one prompt with instructions.

The AI does not receive direct access to PostgreSQL or the rest of the application.

The company name is interpreted by the AI and later matched by Laravel against the `Company` table.

Example:

```text
"Company X" -> Laravel -> company_id = 7
```

MCP is not required for this MVP because the system is performing information extraction from an image, not agentic tool use.

## 4. Output Contract

The AI returns one JSON object using the v6 extraction shape (SPEC 27). `record` contains document-level fields, including the single global commission percentage; each item in `details` contains movement-specific fields in visual order; and `source_totals` contains totals transcribed from the document when present. Pipeline and persistence behavior are specified in SPEC 08 and SPEC 27. The reference image is `test-images/nuevo-formato.png`:

```text
18006 | Villaseñor | 23/11/2026                    <- document number, company, completion date
SEM 46 del 16 al 22 de Noviembre de 2026           <- period
Afiliacion | Banco | Ingreso Terminal              <- movements header
8889067    | LUUM  | $ 236,741.30                  <- one row per movement
Ingreso LUUM          $ 236,741.30                 <- total income
Comision 6.5%         $  15,388.18                 <- global percentage and total commission
Egreso Retorno LUUM   $ 221,353.12                 <- total return
```

```json
{
  "record": {
    "company_name": { "value": "Villaseñor", "confidence": 0.95 },
    "document_number": { "value": "18006", "confidence": 0.95 },
    "completion_date": { "value": "2026-11-23", "confidence": 0.90 },
    "year": { "value": 2026, "confidence": 0.95 },
    "week": { "value": 46, "confidence": 0.95 },
    "week_start_date": { "value": "2026-11-16", "confidence": 0.90 },
    "week_end_date": { "value": "2026-11-22", "confidence": 0.90 },
    "commission_percentage": { "value": "6.5%", "confidence": 0.90 }
  },
  "details": [
    {
      "affiliation": { "value": "8889067", "confidence": 0.95 },
      "bank": { "value": "LUUM", "confidence": 0.95 },
      "income": { "value": "$ 236,741.30", "confidence": 0.95 }
    }
  ],
  "source_totals": {
    "income": { "value": "$ 236,741.30", "confidence": 0.95 },
    "commission": { "value": "$ 15,388.18", "confidence": 0.95 },
    "return_amount": { "value": "$ 221,353.12", "confidence": 0.95 }
  }
}
```

All properties shown in the contract are required, including when a value is not visible. Each extracted field is an object containing `value` and `confidence`.

### Value types and normalization

- `company_name`, `affiliation`, and `bank` use strings or `null`. The company is the text of the header line, not an `EMPRESA:` label.
- `document_number` is a string or `null`, transcribed as printed and never converted to a number.
- `year` and `week` use integers or `null`. A business week is not interpreted as an ISO week.
- `week_start_date`, `week_end_date`, and `completion_date` use `YYYY-MM-DD` strings or `null`. The completion date is printed as `dd/mm/aaaa`. Do not derive dates from the year/week; only transcribe dates supported by the image.
- The model transcribes monetary amounts and `commission_percentage` faithfully as strings, retaining visible currency symbols, grouping/decimal separators, and percent signs. The experimental normalizer accepts only unambiguous patterns and converts accepted values to decimal strings with a period and exactly two fractional digits (for example, `"$1,234.56"` -> `"1234.56"`, `"1.234,56"` -> `"1234.56"`, `"5%"` -> `"5.00"`). Ambiguous forms such as `"1,200"`, `"1.200"`, and malformed values such as `"55.963.03"` remain unconvertible issues; they are not guessed.
- `details` is an array with at least one movement. Array order is the visual order in the document; the backend assigns the persisted `order` value.
- `affiliation` and `bank` are movement-level fields and belong inside each `details` item. A document may contain several banks.
- Movement order comes from each item's array position.
- `commission_percentage` belongs to `record`: one percentage for the whole document, read from the `Comision N%` label. `details` contains no commission, percentage, or return. The summary lines `Ingreso <bank>`, `Comision N%`, and `Egreso Retorno <bank>` are totals, never movements.
- `source_totals` always contains `income`, `commission`, and `return_amount`. If a total is not shown or cannot be read, its value is `null`.

The `source_totals` values are evidence transcribed from the document only. They are not official values and are never used as a fallback: if the percentage is missing, the commission and return stay `null` and the Editor captures the percentage during review.

`document_number` and `completion_date` pass type and format validation and are kept only in the normalized `AIProcessing.result`. They are not copied to `Record`, and `RecordResource` removes them from `ai_processing.normalized_extraction`; a future SPEC can promote them to columns.

## 5. Required JSON Shape and Missing Values

Every expected property must exist. When a field is not visible, is unreadable, or cannot be identified without guessing, return:

```json
{ "value": null, "confidence": 0 }
```

Every expected property must remain present, even if its value is unknown. `confidence` is a number from `0.0` to `1.0`; it is an expression of model confidence, not a statistical probability or business validation.

## 6. Confidence Rules

Each field contains:
- `value`
- `confidence`

Confidence is between `0.0` and `1.0`.
A `null` value requires confidence `0`.

Initial threshold:
- `0.70`

Below `0.70`:
- `LOW_CONFIDENCE`

The application must not present low-confidence values as authoritative.

Suggested UI labels:
- green: high confidence
- yellow: review
- red: missing information
- red: inconsistency

Confidence is not a statistical probability and does not automatically validate a value.

## 7. Multiple Movements

One image always represents one `Record`.

If the image contains several movements:

```text
Image
  -> 1 Record
  -> 3 RecordDetails
```

The system does not create multiple records for one image.

The movements preserve their visual order and Laravel assigns the `order` field.

Laravel assigns movement order from each item's array position.

## 8. Validation Layers

Validation is divided into layers.

### ExtractionValidator

Checks the technical AI contract:
- required properties;
- data types;
- formats;
- confidence;
- `details` structure;
- presence of at least one movement.

### BusinessValidator

Checks business rules:
- commission;
- return;
- sums;
- totals;
- consistency;
- missing data;
- confidence;
- discrepancies with source values.

Example:

```text
Commission = ROUND_HALF_UP(SUM(income) × commission_percentage / 100, 2)   -- once per Record
ReturnAmount = SUM(income) - Commission
```

`ExtractionFinancialCalculator` checks the database ranges and delegates the calculation to `RecordFinancials`, the same class manual capture uses. A missing percentage or income, or a total income above `9999999999.99`, leaves the commission and return `null`; the last case adds `RECORD_TOTAL_OUT_OF_RANGE`. When the calculated income, commission, or return differs from `source_totals`, `RecordExtractionService` adds `SOURCE_TOTAL_MISMATCH` for that total.

The AI may show a commission or return value observed in the document, but the backend calculates the official values.

## 9. ERROR vs NEEDS_REVIEW

### ERROR

Means the extraction could not be processed technically.

Examples:
- Ollama is unavailable;
- timeout;
- missing model;
- JSON cannot be parsed;
- required property is completely absent;
- the response structure cannot be interpreted.

### NEEDS_REVIEW

Means the system has usable information, but a person must review it.

Examples:
- missing field;
- low confidence;
- type is wrong but still identifiable;
- inconsistent calculation;
- different totals;
- doubtful information.

The number of issues is only a UX signal.

Example:

```text
4 elements require review
```

## 10. State Flow

```text
PENDING
  -> PROCESSING
  -> NEEDS_REVIEW
  -> CONFIRMED
```

Technical problem:

```text
PROCESSING
  -> ERROR
  -> RETRY
  -> PROCESSING
```

Incorrect document:

```text
NEEDS_REVIEW
  -> deleted (SPEC 37)
```

A confirmed record can be modified:

```text
CONFIRMED
  -> NEEDS_REVIEW
  -> validation
  -> CONFIRMED
```

Every modification requires history.

## 11. Record Creation From the Start

There is no `Draft` entity.

The `Record` is created from the beginning.

The AI may partially extract:

```text
Record
├── company = Company X
├── week = 38
├── commission_percentage = null
└── details = ...
```

and the record may remain in `NEEDS_REVIEW` until the Editor completes the missing data.

Only `CONFIRMED` is official and enters reports/documents.

## 12. AIService

An abstraction exists:

`AIService`

Its responsibility:
- receive an image and return a structured extraction.

It does not know about:
- `Record`;
- `RecordDetail`;
- business states;
- calculations;
- confirmation;
- report rules.

Initial implementation:

`OllamaAIService`

This allows Ollama to be replaced later without changing the whole application.

## 13. DTOs

The AI result is represented using DTOs:

```text
AiExtractionResult
├── AiRecordData
├── AiRecordDetail[]
└── AiSourceTotals
```

Each field conceptually uses:

```text
AiField
├── value
└── confidence
```

The DTO represents what the AI returned.

The validator decides whether it can be used.

Wrong types are not silently corrected.

Example:

```text
year = "2026"
```

Even if it looks convertible to an integer, it is not transformed automatically.

It is preserved for review.

## 14. Transformation to Domain

Once an extraction is structurally valid:

```text
AiExtractionResult
  -> RecordExtractionService
  -> Record + RecordDetails
```

This service transforms the AI extraction into domain data.

Example:

```text
company_name
  -> Company lookup
  -> company_id
```

Financial logic remains in the backend.

## 15. AIProcessing

Final relation:

```text
Record 1 -> 1 Image -> 1 AIProcessing
```

`Record.ai_processing_id` does not exist.

`AIProcessing` contains:
- `image_id`
- `provider`
- `model`
- `status`
- `result`
- `error`
- `started_at`
- `completed_at`
- timestamps

The production behavior for SPEC 08 uses one logical AIProcessing row per Image. It retains the latest raw provider response privately in PostgreSQL, along with the normalized extraction, issues, provider/model, status, timestamps, and sanitized error diagnostic. The raw response is never exposed by API resources or public logs. A new manual retry replaces the prior logical result/error; call-by-call history is deferred (and is not represented by multiple AIProcessing rows).

## 16. Retry

In SPEC 08 there is one logical processing row per image. The initial queued cycle permits at most three provider calls total for transient connection, timeout, and HTTP 5xx failures. Structural extraction failures and non-transient HTTP 4xx are not retried automatically.

If a technical error occurs:

```text
AIProcessing
ERROR
  -> RETRY
  -> PROCESSING
```

The same `AIProcessing` record is reused. A manual retry is accepted only when the IMAGE Record and its AIProcessing row are in `ERROR`; each manual dispatch makes exactly one provider call, and may be requested again after another failure. Starting that retry clears the previous result so it cannot be mistaken for the current run.

No multiple AIProcessing rows or historical proposals are created for the same image. Only the latest raw/normalized result or error is retained.

If the AI finished correctly but the result only needs review:
- the AI is not called again;
- the Editor corrects the record manually.

If the image is wrong:
- the Editor deletes the record (SPEC 37), which removes its image and AI attempts;
- a new record is created if needed.

## 17. Jobs and Architecture

Processing is asynchronous:

```text
Next.js
  -> Laravel
  -> Image + Record
  -> Queue
  -> ProcessImageJob
  -> AIService
  -> Ollama
```

The job coordinates the process, but it does not contain all business logic.

For the SPEC 08 production pipeline, Record creation, private Image association, and AIProcessing `PENDING` creation are one database transaction. Dispatch happens after commit. The worker marks both processing state machines as `PROCESSING` when it claims the job, then ends with `NEEDS_REVIEW` / `COMPLETED` for a usable extraction or `ERROR` / `ERROR` for terminal failure. Dispatch failure after commit is also persisted as an error. The initial HTTP response is `202 Accepted`; provider outcomes are asynchronous.

Queue timeouts are coordinated as provider request up to 300 seconds, worker 330 seconds, and database queue `retry_after` 360 seconds. AI results are never confirmed automatically. This flow creates no History events; audit history is a later workflow concern.

Architectural flow:

```text
Frontend
  -> Laravel API
  -> Queue
  -> Worker
  -> AIService
  -> Ollama
```

## 18. AI Infrastructure

Ollama is used initially as a local model server.

The application does not depend on Ollama being on a specific machine.

Provisional architecture:

```text
Laravel Worker
  -> AIService
  -> HTTP
  -> Ollama on secondary PC
```

The SPEC 06 controlled comparison tested three models on five representative images, with two serial runs per image. The recommended initial candidate for SPEC 08 is `qwen2.5vl:3b`, selected by the specified priority order because it had the highest field-level agreement (138/154). Its ten outputs failed the structural contract due to null values with non-zero confidence, and its movement counts were correct in four of ten runs. It remains a candidate for human-reviewed extraction, not a claim of production accuracy. See [`ai-spike/benchmark-v4.md`](ai-spike/benchmark-v4.md) for metrics and alternatives.

The benchmark does not establish a minimum semantic accuracy gate or block SPEC 07/SPEC 08.

Measure:
- processing time;
- RAM usage;
- accuracy;
- JSON quality;
- the model's ability to interpret real images.

## 19. Prompt

The MVP uses a single prompt for the current document format.

The current production prompt is v6 (SPEC 27), versioned in [`../backend/resources/ai/prompt-v6.txt`](../backend/resources/ai/prompt-v6.txt) and loaded through `OllamaAIService::PROMPT_VERSION`. It describes the layout of the new format: the `<number> | <company> | <date>` header, the period line, the `Afiliacion | Banco | Ingreso Terminal` table, and the three summary lines. Movement rows end before the first line that starts with `Ingreso`. A real affiliation is a number. The summary lines are totals, never movements, and the percentage is read from the `Comision N%` label. The prompt also keeps the earlier rules: transcribe visible values, preserve movement order, use `null` with confidence `0` for missing or unreadable data, and return only the expected JSON. Dates are returned as ISO strings without being derived from the period. Monetary values and percentages are transcribed faithfully; deterministic numeric normalization happens after extraction.

The format before SPEC 27 (`EMPRESA:`, `SUCURSAL`, per-row commission; `test-images/prueba1`–`prueba5`) is no longer supported, and there is no format detection. Prompt v5 remains in the git history only. The first v6 wording turned the three summary lines into movements, and the rules above fixed it; see the SPEC 27 entry in [`frontend/verification-log.md`](frontend/verification-log.md).

The experimental prompt v4 remains versioned in [`ai-spike/prompt-v4.txt`](ai-spike/prompt-v4.txt) as benchmark history.

## 20. Final Principle

AI proposes.

The backend validates and calculates.

The person reviews and confirms.

Only `CONFIRMED` is official information.
