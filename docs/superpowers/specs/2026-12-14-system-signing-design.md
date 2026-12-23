# System signing: HR and the CEO sign their own line (design)

Date: 2026-12-14. Owner answers of 2026-12-14 (module 3). Replaces the one-signature «اعتماد» of the experience certificate and the
leave request (Step 1 design, `2026-11-13-uniform-hr-pdfs-design.md`, "approve").

## Rules (owner)
- HR and the CEO sign from the system on every paper that has their line. Each signs only their own line, independently, at any time.
- A line keeps its dots until it is signed; the signer's stored signature image («توقيعي») replaces them.
- The second signature redraws the same signed copy (one signed row per serial). Every signature is its own audit event.
- A new signature image is used only on papers signed after it; a signed paper keeps the version it was signed with.
- The leave request is signable only once the leave is approved (as before); the rule «only the decider signs» is dropped.
- «توقيعي» (changed by the owner, 2026-12-23): the signer types a name and picks one of five styles from a short list (a line under the name, a looped tail, a ring, two strokes, a wave); drawing and uploading left the page. The browser draws the picture and sends it as a PNG to the same endpoint, so the API, the stored versions and the papers are unchanged. The saved one is shown; replaceable by its owner; old versions kept. The employee's own signature on an early-leave permission is still drawn.

- The site manager signs too (owner, 2026-12-23): everyone who prints a paper can sign it. They get «توقيعي» and sign «المدير المسئول»
  (`manager`) on the four papers they print: advance_request («رأي المدير المسئول» › «التوقيع/»), late_permission,
  early_leave_permission and early_leave_letter («المدير المسئول/», beside the printed name). Only for employees in reach on the
  request's date, only on the advance copy without the salary, and on the letters only the manager the paper names. Permission
  `hr_forms.sign_manager.own`, granted to the role `manager`; blocked in view-as like the other two.

## Lines per paper (HR and the CEO)

| Paper (`form_type`) | `hr` line | `ceo` line |
|---|---|---|
| experience_certificate | — | «مدير الشركة» |
| leave_request | «توقيع الموارد البشرية» | «توقيع مدير الشركة» |
| advance_request | «توقيع المالية/» (owner: HR signs it) | «مدير الشركة» › «التوقيع/» |
| overtime_request | «الموارد البشرية/» | «مدير الشركة/» |
| late_permission | «الموارد البشرية/» | «مدير الشركة/» |
| early_leave_permission | «الموارد البشرية/» | «مدير الشركة/» |
| early_leave_letter | «توقيع الموارد البشرية/» | «توقيع مدير الشركة» |
| warning | «الموارد البشرية/» | «مدير الشركة/» |
| clearance | «إدارة الموارد البشرية (HR) … التوقيع/» | «مدير الشركة» |
| end_of_service_bonus | — | «مدير الشركة» |
| job_offer_letter | «قسم الموارد البشرية» | — |
| resignation_letter, mobile_line_receipt, payslip | — | — |

## Data
- `PdfType::signLines()` lists the paper's lines; `hr` needs `hr_forms.sign_hr`, `ceo` needs `hr_forms.sign_ceo` (scope all).
  A migration adds both and grants `sign_hr` to the role `hr` and `sign_ceo` to the role `ceo`. ⚑ The developer role gets neither;
  the developer console can grant them.
- The signed row (`stage = signed`, same serial, `unsigned_export_id`) keeps `snapshot.stamps`:
  `{line: {signer_id, signature_image_id, signature_version, signed_at}}`. Signing a second line merges into it, sets
  `status = pending` and a new `storage_path`, and queues the render again; the older file stays on disk.
- A signed row made by the old «اعتماد» (no `stamps`, a `signature_image_id`) renders as before: the certificate's image on `ceo`, the
  leave's on its `stamp_line` (`company_manager` = `ceo`). Signing its other line first turns the old stamp into `stamps`.
- A later migration deletes `hr_forms.approve` and `hr_forms.approve_leave_request`, which nothing checks any more (owner, 2026-12-14).

## API
- `POST hr-form-exports/{export}/sign` `{line: manager|hr|ceo}`, `permission:hr_forms.sign_hr,hr_forms.sign_ceo,hr_forms.sign_manager`, 202 with the signed row.
  `{export}` is the unsigned copy or its signed row. Refusals in order: 422 `line` not on the paper; 404 not visible; 403 the caller
  lacks the line's permission; 409 the unsigned copy is not ready, of an old layout or regenerated; 409 the paper's own rule (leave not
  approved); 409 the line is already signed by someone else (signed by the caller: the signed row, a replay); 422 `signature` when the
  caller has no stored signature.
- Audit `SIGNED` on the signed row: `{line, signature_version, serial_number}`.
- A row's `actions` gain `sign_hr` / `sign_ceo` (and lose `approve`): on the unsigned copy while it has no signed row, else on the
  signed row; only for a line the caller may sign and nobody signed yet. Rows also carry `signed_lines`.
- `awaiting_approval=1` lists exactly the rows whose actions include a sign action. Retry of a signed row needs a sign permission of
  one of its lines.
- View-as blocks `hr_forms.sign_hr` and `hr_forms.sign_ceo`, as it blocked the approve permissions: a developer never stamps the
  target's stored signature.
- The old `POST …/approve` route is removed.

## Papers
- `x-pdf.line` and `x-pdf.sign-line` take `stamp` (an image data URL): when set, the image stands where the dots were.
- Headings with no dots («مدير الشركة», «قسم الموارد البشرية») show the image under them when stamped.
- The stamp styles print only on a signed copy, so an unsigned copy's HTML stays byte for byte.
- A `sign-line`'s hand date run («التاريخ/ … / … / 20م») stays dotted beside the image: the system does not fill the signing date
  (owner, 2026-12-14).

## UI
- The PDF panel shows «توقيع الموارد البشرية» / «توقيع مدير الشركة» for the caller's own line, and on a signed row which lines are signed.
- The issued-forms page's filter is renamed «بانتظار توقيعي» and keeps its place.
