# Step 4 plan for the advance request and the overtime request in the company's framed style

HR prints the advance request and the overtime request from an attendance request, and a site manager prints the advance. Both
still print in the IBM Plex look on `pdf.layout` that the owner rejected. This plan rebuilds both on the Step 3 page shell in the
company's framed style with the STIS logo, then deletes the old layout and the Plex PDF fonts. The rule it enforces is that each
form is one A4 page that the owner approved from images, the manager's advance copy holds no salary line, and each of the 46
Step 3 PDFs keeps a twin that `scripts/pdf-measure.py compare` reports identical within 0.10 pt and 0 pixels. The spec is
`docs/superpowers/specs/2026-11-20-uniform-hr-pdfs-step-4-design.md`. There is one PR, `step-4`, into `main`, on branch
`claude/pdf-step-4-plan` in WORKTREE `/Users/yousefhasabo/HRMS-Smart TECH/.claude/worktrees/unruffled-greider-3f7a8d`. It holds
Slice 0 (groundwork), Slice 1 (the advance, Gate 4.1), Slice 2 (the overtime, Gate 4.2) and Slice 3 (removal), after Gate 4.0.

## How to read this

One box is one unit of work. Every box names the evidence that checks it. A nested box is a sub-step of the box above it.
Check a box only when its evidence exists, a file, a log line, a screenshot, a test run, or a SHA. The body is a how-to. The
appendices explain and record.

The program runs `pstack/skills/poteto-mode/playbooks/feature.md` once per slice, driven by the controller chat in the short
sessions of the next section. The owner approves Gates 4.0, 4.1 and 4.2, then the controller opens the PR. The other developer
reviews it, and it merges only on the owner's explicit word.

Tests alone are not sufficient verification. A PR is verified only when its unit, live, and perf boxes are all checked.

The owner's standing rules override the pstack skeleton in these places. Each deviation below has that one reason.

- The controller chat plans, dispatches, judges and commits. It commits by explicit path with `git add -- <paths>`. It never stages `CLAUDE_HANDOFF.md`, which it updates for the next session and leaves modified.
- Every other task goes to a fresh Opus subagent at effort high (`pstack:poteto-agent`, `model: "opus"`, `effort: "high"`), briefed with NOTES `briefs/brief-common-build.md`.
- Each slice has ONE build agent and ONE independent verifier that changes nothing and reruns every check and the slice's lanes. When a gate follows the slice, the same verifier then makes the gate images. The controller commits only after the verifier reports clean. A fix round is a fresh build agent with the consolidated scope, then a fresh verifier.
- Subagents run one at a time, with no parallel waves (owner, 2026-11-22). One agent at a time runs the backend, because there is one Docker daemon and one throwaway database. The owner plan's "4a ∥ 4b" runs as a sequence.
- The execution playbook is `playbooks/feature.md` per slice, not `playbooks/autopilot-full.md` or `playbooks/autopilot-stack.md`.
- Step 4 is ONE PR, opened only after the owner approves Gates 4.1 and 4.2. Its base is `origin/main`. There is no rebase, no force-push and no squash. It merges with a merge commit, only on the owner's word. The slices sit inside one PR section, so the sub-blocks repeat once per slice.
- A change to what a form prints is approved by the owner from images before any PR. Every gate report and every question to the owner is in Arabic. Images go to the owner as files from NOTES. There is no video, because a PDF does not move.
- The live lanes are named scenarios of the real-render smoke, run in sequence by one verifier on this Mac. Each slice keeps only the lanes that prove what no unit test proves. These are the regression twins, the pay gate on both copies with its salary-leak mutation, the one-page fit, and the new form's measured rules. Perf has its own block. Appendix B names each lane that was cut and why.
- Nothing is downloaded without the owner's word. An agent that needs a download stops and names the file, the source and the size.
- The controller ends each session at its exit in the Sessions section, or earlier at about 35% context, with a hand-over note in NOTES.
- The repo has no CI. Nobody calls the PR green.

**Token rules.** The owner asked on 2026-11-26 for fewer steps per session and fewer tokens. These rules hold in every session and every brief.

- Each session reads `CLAUDE.md`, `CLAUDE_HANDOFF.md`, the last hand-over, its own row of the Sessions table, and only the plan headings that row names. It does not re-read the whole plan, the spec or the Step 3 documents. `CLAUDE_HANDOFF.md` stays on the list because the project `CLAUDE.md` requires it at every session start.
- A brief points to files, headings and line ranges. It never pastes their content.
- NOTES `briefs/brief-common-build.md` holds every instruction that repeats across briefs, once. A brief adds only its own task.
- A subagent's reply is at most 10 lines. Its full output goes to NOTES files, which the controller reads only when a check fails.
- When a gate follows a slice, one agent verifies and then captures the gate images.
- No agent reads the same large file twice in a session.

## Sessions

The program runs as nine short sessions on the same worktree and branch. Each session has one goal and dispatches at most 3
subagents, one at a time. It ends at the exit in its row, a commit, a gate question or an agent's output that the next session needs, then writes NOTES `HANDOVER-step-4-S<n>.md`
of at most 30 lines with the last SHA, the next unchecked box, every open finding and the next session's first action. A fix
round or a gate loop that would need a fourth agent ends the session there, and the next session starts with that round.
Merge stays the owner's word and is never a session's exit.

| Session | Goal | Reads in this plan | Agents, in order | Exit |
|---|---|---|---|---|
| S1 | Arm the program | Sessions, Arm the program, Spawn owners | A docs agent refreshes the worktree plan from NOTES with a `cmp` check, records Gate 4.0 in spec section 14 and the wording table, and writes `briefs/brief-common-build.md`. The controller commits C0 and asks the owner for «ابدأ». After the go, the environment agent. | C0 SHA, the owner's go, and NOTES `env/README.md`, each in `decisions.tsv` |
| S2 | Slice 0 committed | Slice 0, Boot recipe, Verdict and merge | The Slice 0 build agent (steps 1 to 3), the Slice 0 verifier, then after commits C0.1 to C0.3 the archive verifier of C0.1 and C0.2 | C0.1, C0.2 and C0.3 SHAs and the two archive suite logs |
| S3 | The advance built and shown | Slice 1, Boot recipe | The Slice 1 build agent (the fit, and steps 2 and 3 only if it fits), then the Slice 1 verifier, who also captures the Gate 4.1 images | C1 and the Gate 4.1 question sent, or the no-fit question sent |
| S4 | Gate 4.1 approved | The Slice 1 review gate | One loop round per change request (a fresh build agent, a fresh verifier who captures), then the goldens agent on «أعتمد» | The advance rows in `$G4/INDEX.tsv`, or the next loop question |
| S5 | The overtime built and shown | Slice 2, Boot recipe | The Slice 2 build agent, then the Slice 2 verifier, who also captures the Gate 4.2 images | C2 and the Gate 4.2 question sent |
| S6 | Gate 4.2 approved | The Slice 2 review gate | As S4, for the overtime | The overtime rows in `$G4/INDEX.tsv`, or the next loop question |
| S7 | Slice 3 committed | Slice 3, the first two boxes of Close the PR | The Slice 3 build agent, then the Slice 3 verifier, who also runs the first closing checks | C3 SHA |
| S8 | Reviews settled and docs written | Close the PR | The review agent, a fix agent for the accepted findings and the C4 docs, then a verifier of what the fix touches | The fix commits and C4 SHA |
| S9 | The PR open | Close the PR, PR mechanics, Merge | The final verifier at the exact PR head, who also runs the deploy listing and writes the deploy note, then a writer for the PR body | The PR URL and the Arabic closing report to the owner |

The map differs from the controller's eight-session draft in two places. S3 and S5 end with the gate question, because the
token rules make the verifier the capture agent, and it captures from the tree it verified, before the commit. S8 is split
into S8 and S9, because review, fix, fix verification, a final verifier after the last commit and a PR writer are five agents.

## Program checklist

### Arm the program

- [ ] Commit C0 in S1. It holds only the wording table, the spec and this plan.
  - [x] Copy this plan to WORKTREE `docs/superpowers/plans/2026-11-20-uniform-hr-pdfs-step-4.md`. Evidence is row `2026-11-24T02:00:00Z` (`spec-apply`) in `decisions.tsv` and the `cmp` measured on 2026-11-26 in NOTES `HANDOVER-step-4-plan-2.md`. That copy predates the session map.
  - [ ] Refresh the worktree copy from NOTES `plan/2026-11-20-uniform-hr-pdfs-step-4.md` at the start of S1. Pass when `cmp` of the two files exits 0.
  - [ ] Record Gate 4.0 in spec section 14, each question answered with its default on 2026-11-26. Fill the wording table's approval columns with «موافق» and 2026-11-26. Evidence is a `decisions.tsv` row.
  - [ ] `git add -- docs/superpowers/specs/2026-11-20-hr-pdf-wording-tables-step-4.md docs/superpowers/specs/2026-11-20-uniform-hr-pdfs-step-4-design.md docs/superpowers/plans/2026-11-20-uniform-hr-pdfs-step-4.md`, then commit. Evidence is the C0 SHA in NOTES `decisions.tsv`.
- [ ] State the protocol and this plan to the owner in Arabic, then stop. Start execution only on the owner's «ابدأ». Evidence is the owner's words, logged in `decisions.tsv`.
- [ ] Each agent reads the trunk rules once, with `git show origin/main:CLAUDE.md`, `git show origin/main:backend/CLAUDE.md` and `git show origin/main:docs/coding-standards.md`, as `briefs/brief-common-build.md` says. A brief names any other page the agent needs, such as a pstack skill under `/Users/yousefhasabo/.claude/plugins/cache/cursor-plugins/pstack/0.15.29/`. The controller reads only what the token rules list.
- [ ] Skipped in Claude Code. The `/loop 1h` audit tick, Bugbot triage and one cloud VM per lane have no Claude Code form here. The controller audits the run against this plan at each session's exit and logs a row in `decisions.tsv`. This box replaces every skip line in the slices.
- [ ] Post a status message to the owner, in Arabic, only at a gate, on a blocker, or on a decision only the owner can make. Evidence is the message and its `decisions.tsv` row.
- [ ] On the owner's hold or stand-down, send the running agent a zero-writes order at once.
- [x] Gate 4.0. On 2026-11-26 the owner answered all 13 questions of NOTES `owner-questions-ar.md` with «موافق على الافتراضي», so every default of spec section 14 and every draft proposal of the wording table stand. Evidence is row `2026-11-26T00:00:00Z` (`gate-4.0`) in `decisions.tsv`. No answer differs from a default, so no rework applies and Slice 1 may start once Slice 0 is committed. Question 13, the forms count in `CLAUDE.md`, is a separate small change outside this PR.

### Spawn owners

- [ ] Confirm that Feature playbook steps 1 and 2 are done, and write the Feature throughput checkpoint into `decisions.tsv`. The `how` output is NOTES `how-old-forms.md`, `how-shell.md`, `how-references.md` and `how.md`. The `architect` output is NOTES `design/runner-A.md`, `design/runner-B.md` and `design/judgment.md`. The checkpoint records these facts. The environment agent blocks every runner. Slice 0 step 1 pins the identity hashes before step 3 edits the shell. Gate 4.1 blocks Slice 2, because Slice 2 reuses the family the owner approved on the advance. No workstream is independent, because one agent runs at a time and the slices share `PdfApiTest.php`, `render-hr-form.php`, `smoke-hr-forms.sh`, `pdf-measure.py` and `page.blade.php`. The shared mutable state is the worktree, the Docker daemon and the `hrms-wt-pg` database `hrms_step4`. The smallest safe decomposition is one build agent and one verifier per slice, and each build step still ends in its own red and green logs.
- [ ] Write NOTES `briefs/brief-common-build.md` (new) in S1 from NOTES `brief-common.md`. Replace the planning-only lines with this plan's rules and the token rules. The file holds once every line that repeats across briefs. These are the skills `ponytail:ponytail`, `andrej-karpathy-skills:karpathy-guidelines` and `superpowers:test-driven-development` (the owner plan requires the last one at `docs/superpowers/plans/2026-11-13-uniform-hr-pdfs.md:157-159`), the three trunk reads, the paths of the boot recipe, the hard limits, the reply of at most 10 lines and where full output goes. A brief then names only its plan heading, its spec sections and its data shape. Say "you are the backend runner" only to the one agent that runs containers now. Evidence is the file.
- [ ] Set up the runner environment with one agent, the environment agent, before Slice 0. Evidence is NOTES `env/README.md` (new) with every value below.
  - [ ] Create `$N/env/wt-run.sh` (new) from STEP 3 NOTES `env/wt-run.sh`, with `WT` defaulting to WORKTREE, the database `hrms_step4` and the test container prefix `hrms-step4-testpg-`. Create the database with `docker exec hrms-wt-pg createdb -U hrms hrms_step4`, then run `bash "$N/env/wt-run.sh" php artisan migrate --force`.
  - [ ] Check that the lock files match the Step 3 worktree with `git -C "$WT" diff --quiet 8e97c05 origin/main -- backend/composer.lock frontend/package.json frontend/package-lock.json`. Then clone the dependencies with `cp -Rc "/Users/yousefhasabo/HRMS-Smart TECH/.claude/worktrees/pdf-step-3-restart-4b9d0f/backend/vendor" "$WT/backend/vendor"` and the same for `frontend/node_modules`. Both clones are new and git-ignored, because WORKTREE has neither today. On a lock difference, stop and ask. `backend/composer.json` differs only by the `deptrac` script, which runs from the mounted file.
  - [ ] Write `backend/.env` (new) from `backend/.env.example` with the values STEP 3 NOTES `env/README.md` lists, and `DB_DATABASE=hrms_step4`. The file is git-ignored.
  - [ ] Export trunk with `mkdir -p "$N/trunk" && git -C "$WT" archive origin/main | tar -x -C "$N/trunk"`, then `cp -Rc "$WT/backend/vendor" "$N/trunk/backend/vendor"` and `cp "$WT/backend/.env" "$N/trunk/backend/.env"`. Record the trunk SHA in `$N/trunk/SHA`.
  - [ ] Record on trunk the full suite count (`WT="$N/trunk" bash "$N/env/wt-run.sh" php artisan test`), the frontend count (`npm run test` in WORKTREE `frontend/`), `WT="$N/trunk" bash "$N/env/wt-run.sh" composer deptrac`, the Chromium build and the three font hashes of the boot recipe. Later slices compare against these numbers, not Step 3's 1088 and 968.
- [ ] Follow the order of the Sessions table. Each session starts only after the previous one reached its exit.
- [ ] Hold the file boundaries. The PR touches only the paths in its **Files.** blocks and in the closing docs commit. Nothing under `.claude/`, no lock file, no migration, no route and no permission. A step that needs another path stops and asks the controller.
- [ ] Hold the review gate. Slices 1 and 2 change what HR prints. Each waits for the owner's word on its images before the next slice or the PR.

### PR mechanics, for every PR

- [ ] Resolve the forge once. Run `command -v origin`. When it fails, use `gh` and record the fallback in `decisions.tsv`.
- [ ] Open the PR ready, never draft, per **Opening a PR**, with `gh pr create --base main`, and only after the owner approves Gates 4.1 and 4.2.
- [ ] Run pint, PHPStan, `npm run lint` and `npm run build` once before the PR-facing push. Push with hooks on, never with force.
- [ ] Run the pstack `no-comments` skill over the diff before review, as a report only. `deslop` from `cursor-team-kit` is not installed here, so the S8 review agent runs `ponytail:ponytail-review` over the diff in its place.
- [ ] Do not rebase. When `git merge-tree --write-tree origin/main HEAD` reports a conflict, or `main` moves before the PR, the controller merges `origin/main` into the branch with a merge commit and a fresh verifier reruns the closing checks.

### Verdict and merge, for every PR

- [ ] The verifier runs the slice's live lanes on each slice's build before its commits, and the closing verifier runs the closing checks once more at the exact PR head. A fix round gets a fresh verifier on the fixed working tree, which reruns the lanes the fix can touch and every golden compare.
- [ ] Clean only when every lane passes. A finding goes back to a fresh build agent with the original brief, every later order, and the verifier's report. A finding filed as a note is still a finding.
- [ ] The owner approves Step 4 before the merge (owner plan, Gate 4). The PR merges with a merge commit. No squash and no rebase. The repo has no CI, so the report never calls the PR green.

### Boot recipe, for every live lane

The verifier runs every lane in WORKTREE on the slice's build, one after another.

- [ ] Set the paths. Quote them, because they hold spaces.
  ```sh
  WT="/Users/yousefhasabo/HRMS-Smart TECH/.claude/worktrees/unruffled-greider-3f7a8d"
  N="/Users/yousefhasabo/Library/Application Support/Claude/side-session-notes/local_9fd59b2a-fa73-443f-a5b1-590cbc6f3451/step4"
  S3="/Users/yousefhasabo/Library/Application Support/Claude/side-session-notes/local_4b561e1b-c82a-40a2-a11d-71b5443202a4/step3r"
  ENV="$N/env"; G3="$S3/baseline/approved"; G4="$N/baseline/approved"; V="$N/verify/<gate>"
  ```
- [ ] Record `git -C "$WT" rev-parse HEAD` and `git -C "$WT" status --short` in `$V/head.txt`. The head is the last commit, and `git status --short` lists only ` M CLAUDE_HANDOFF.md` and the files the build agent handed back since that commit.
- [ ] Check the renderer and the fonts before the first compare. `docker run --rm --pull=never hrms-php /usr/local/bin/hrms-chromium --version` prints 156.0.8078.79, and `shasum -a 256 "$WT"/backend/resources/pdf/fonts/{markazi-text-arabic-700-normal.woff2,markazi-text-latin-700-normal.woff2,Carlito-Bold.ttf}` starts with `43f5b89a`, `99a6340f` and `0f62ab34`. On a mismatch, report and stop.
- [ ] Build the goldens folder the smoke reads. `mkdir -p "$V/goldens" && cp -Rc "$G3/." "$V/goldens/"`, and from Slice 2 on also `cp -Rc "$G4/." "$V/goldens/"`. The smoke reads only the PDFs, so the overwritten `INDEX.tsv` in that copy is never read. Each "all approved" loop reads its own `INDEX.tsv` in `$G3` or `$G4`.
- [ ] Render one case with `mkdir -p "$V/<form>/<case>" && HRMS_PDF_IMAGE=hrms-php HRMS_SMOKE_FORM=<form> HRMS_SMOKE_CASE=<case> HRMS_SMOKE_GOLDENS="$V/goldens" bash "$WT/scripts/smoke-hr-forms.sh" "$V" > "$V/<form>/<case>/smoke.log" 2>&1`. The smoke writes `$V/<form>/<case>[/<run>]/unsigned.pdf`, plus `signed.pdf` for the leave and the certificate, and runs the compare or the check itself.
- [ ] Make each image with `pdftoppm -r 150 -png -singlefile <pdf> <pdf without .pdf>`. Keep each compare's own `report.txt` and `diff.png` and each check's `-check.txt`.
- [ ] Save every screenshot under `$V/lanes/` and return the paths with the report. Never write under `.claude/`.

## Build Step 4 in one PR (step-4)

**Depends on.** None. The branch is at `origin/main` `73ae470` before C0. Steps 1, 2 and 3 of the owner plan are merged (PRs #63, #64 and #77).

### Slice 0. Lay the groundwork that prints nothing new

**Files.**

- [ ] Create `backend/tests/RendersHrForms.php` (new) and `backend/tests/Feature/HrHtmlIdentityTest.php` (new). Edit `backend/tests/Feature/HrLeaveRequestFormTest.php`, `backend/tests/Feature/HrExperienceCertificateTest.php`, `backend/tests/Feature/PdfManagerAdvanceTest.php` and `backend/tests/Feature/PdfApiTest.php` (step 1).
- [ ] Edit `backend/tests/Smoke/render-hr-form.php`, `scripts/smoke-hr-forms.sh` and `scripts/pdf-measure.py` (step 2).
- [ ] Edit `backend/resources/views/pdf/page.blade.php`. Create `backend/resources/views/components/pdf/line.blade.php` (new) and `backend/resources/views/components/pdf/sign-line.blade.php` (new). Edit `backend/tests/Feature/HrFormViewsTest.php` (step 3).

**Build.**

- [ ] Step 1, commit C0.1. Lay the PHPUnit groundwork (spec sections 4, 9 and 10, Slice 0 item 1). The data shapes are the `RendersHrForms::html(string $id): string` trait, the sorted `MANAGER_KEYS` list of 15 keys, and two pinned sha256 values.
  - [ ] Write `HrHtmlIdentityTest` first. `test_the_leave_female_html_is_unchanged` and `test_the_certificate_female_html_is_unchanged`, both unsigned, under `AttendanceFixtures::cairo()` with every printed value fixed. Capture both hashes before any shell edit. Run the test twice in one suite and once on a fresh database, and pin the hashes only when all three runs agree. Save the three runs under `$N/verify/s0/step-1-identity-{1,2,3}.log`.
  - [ ] Write the `PdfManagerAdvanceTest` changes first. `MANAGER_KEYS` asserts the exact sorted key list of the manager's snapshot. `SALARY_PHRASES` (`:32`) stays the list forbidden on the manager's HTML. In the same test, each case requires a pair on HR's HTML of the same request. The pair is the salary label for the employee's gender and the figure, or «غير متاح» when the salary is null. For the male fixture worker (`tests/AttendanceFixtures.php:54`) it is «راتب الموظف» and `8765.43`. The constant holds both genders' labels and the English strings, so it can never be present whole on one copy. Keep the no-pay read test (`:85-116`) and every list, show, download, retry and supersede negative as they are.
  - [ ] Move the copied `html()` helpers in `HrLeaveRequestFormTest.php:377`, `HrExperienceCertificateTest.php:276`, `PdfManagerAdvanceTest.php:431` and the inline blocks in `PdfApiTest.php` onto the trait. No other assertion changes.
- [ ] Step 2, commit C0.2. Rebuild the proof tools (spec sections 8 and 10, Slice 0 item 2). The data shape is the one `CASES` table, now holding the advance's `hr` and `manager` runs and one `salary` array per gender.
  - [ ] Make `absent` match through `flat` on `$haystack`. Delete the `PDFTOTEXT`, `PDFINFO` and `PDFFONTS` overrides (`smoke-hr-forms.sh:25-30`), unless a grep of STEP 3 NOTES `env/` finds a use, in which case they stay and the build agent reports it.
  - [ ] Make the driver honour the employee type, with `daily_wage` in place of `salary` for a day laborer, because `EmployeeService::create` refuses a day laborer without it (`EmployeeService.php:597-605`). Also honour the gender, the typed fields from `values`, repayment, `previous_advance`, remarks and a null hire date. Render the advance case as two runs, `hr` and `manager`, of one employee and one attendance request in one database. Print each case's gender and expected salary text. Remove the `advance-request-no-pay` form name.
  - [ ] Add the advance cases `female`, `male`, `day-laborer` and `empty` and the overtime cases `female`, `male` and `empty`, each `'twin' => false`. Write the phrases as wording only and the `salary` arrays from today's Plex render. `fonts` stays empty for both forms in this slice.
  - [ ] Open `pdf-measure.py check` to `advance-request` and `overtime-request` with the rules of spec section 9 whose constants do not depend on the design. Any other form name is still refused.
  - [ ] Run the mutation on today's view in the working tree and do not keep it. Make the salary row of `advance-request.blade.php` print with no condition. Save the red `PdfManagerAdvanceTest` run and the red smoke `manager` run under `$N/verify/s0/step-2-mutant-{phpunit,smoke}.log`, then restore the file and save `git status --short`.
- [ ] Step 3, commit C0.3. Add the shell family and the two components (spec sections 4 and 5, Slice 0 item 3). The data shape is the `frame-logo` paper value with one guarded block, and the props `label` and `value` of `x-pdf.line` and `label` of `x-pdf.sign-line`.
  - [ ] Write the `HrFormViewsTest` cases first. `test_an_empty_line_prints_the_label_and_the_leader_and_no_bdi`, `test_a_filled_line_prints_the_value_in_a_bdi_then_a_leader_whose_first_five_periods_are_one_nowrap_unit` and `test_a_sign_line_prints_its_date_run_at_the_left`, each with `Blade::render`. Widen the non-empty assertion (`:43`) to count `$snapshot[` in echoes or component attributes.
  - [ ] Build the guarded `@if ($paper === 'frame-logo')` block at column 0 in `page.blade.php`, the frame CSS and `.paper` div for `frame` and `frame-logo`, the logo `<img>` and `<h1>{{ $title }}</h1>`, and the two components with no whitespace between tags. No view uses them yet. `HrHtmlIdentityTest` passes unchanged.
- [ ] Commits C0.1, C0.2 and C0.3. After the Slice 0 verifier reports clean, the controller commits each step by explicit path from the build agent's per-step list, in that order, with the SHA in `decisions.tsv`. They separate by path, because the three lists above share no file. C0.1 lands before C0.3, so the shell edit is proven against hashes committed from the base (spec section 13, item 4).
  - [ ] Run C0.1 and C0.2 on their own, because the verifier ran only the combined tree. A fresh verifier exports each with `mkdir -p "$N/c0.<n>" && git -C "$WT" archive <C0.n SHA> | tar -x -C "$N/c0.<n>"`, copies `vendor` and `.env` into it as for the trunk export, and runs `WT="$N/c0.<n>" bash "$ENV/wt-run.sh" php artisan test`. Pass when both report 0 failed. Save the logs under `$N/verify/s0/c0.<n>-suite.log`.

**You see.**

- [ ] After step 1, `HrHtmlIdentityTest` passes three times with the same two hashes, and the full suite passes.
- [ ] After step 2, the advance `female` smoke writes `advance-request/female/hr/unsigned.pdf` and `advance-request/female/manager/unsigned.pdf` and exits 0. The `hr` log shows the salary array found, and the `manager` log shows it absent.
- [ ] After step 3, `HrHtmlIdentityTest` passes with the step 1 hashes, and all 46 Step 3 twins report `RESULT identical within 0.10 pt and 0 pixels`.

**Verify, unit.** Tests alone are not sufficient verification. A PR is verified only when its unit, live, and perf boxes are all checked.

- [ ] Each step's new tests fail before its code and pass after it. The build agent saves both runs under `$N/verify/s0/step-<n>-{red,green}.log`. Step 1's guards cover code that exists today and cannot be red first, so step 1's evidence is the three identity runs and the step 2 mutation runs.
- [ ] Prove the hashes come from the base. Copy the trunk export to `$N/trunk-identity` with `cp -Rc`, copy `backend/tests/RendersHrForms.php` and `backend/tests/Feature/HrHtmlIdentityTest.php` into it, and run `WT="$N/trunk-identity" bash "$ENV/wt-run.sh" php artisan test --filter=HrHtmlIdentityTest`. Pass when it passes on trunk.
- [ ] Run the HR-form subset. `bash "$ENV/wt-run.sh" php artisan test --filter='HrLeaveRequestFormTest|HrExperienceCertificateTest|HrOvertimeRequestFormTest|HrAdvanceRequestFormTest|HrSignatureTest|PdfApiTest|PdfManagerAdvanceTest|ArabicFormDateTest|ArabicServiceDurationTest|PdfValueSizeTest|HrFormViewsTest|HrHtmlIdentityTest'`. Pass when it reports 0 failed.
- [ ] Run the full backend suite. `bash "$ENV/wt-run.sh" php artisan test`. Pass when 0 failed and the count is above the trunk count in NOTES `env/README.md`.
- [ ] Run `bash "$ENV/wt-run.sh" vendor/bin/pint --test`, `bash "$ENV/wt-run.sh" vendor/bin/phpstan analyse --no-progress --memory-limit=1G` and `bash "$ENV/wt-run.sh" composer deptrac`. Pass when pint passes, PHPStan reports no errors, and deptrac exits 0 with 0 violations.

**Verify, live.** Tests alone are not sufficient verification. A PR is verified only when its unit, live, and perf boxes are all checked. Three lanes on `opus high` at the PR head, per the boot recipe, run in sequence by the Slice 0 verifier. Here the PR head is the Slice 0 build in the working tree, before commits C0.1 to C0.3. `$V` is `$N/verify/s0`.

- [ ] Lane 1. Regression twins. Render every leave and certificate case with the goldens folder, the no-twin cases leave `sick`, `empty`, `leader-1` to `leader-4` and certificate `halves-full` included, and the overtime cases `female`, `male` and `empty` on today's view. Save `lane-01-leave-long-1-signed.png`. Pass when every invocation exits 0, all 46 Step 3 twins report identical, `pdf-measure.py check` exits 0 on each no-twin case, and the overtime phrases hold wording only. If a twin differs, rerun that case at trunk with `bash "$N/trunk/scripts/smoke-hr-forms.sh"` before reporting, to tell the environment from the change.
- [ ] Lane 2. Pay gate on both copies. Render advance `female`, `male`, `day-laborer` and `empty` on today's view. Save `lane-02-advance-female-hr.png` and `lane-02-advance-female-manager.png`. Pass when every invocation exits 0 on both runs, each `hr` run finds its gender's salary array, and each `manager` run forbids it and passes. For `day-laborer`, the driver created a day laborer with no salary in force, the `hr` run prints «غير متاح» with the salary label, and the `manager` run prints neither. For `empty`, the driver accepted no department and a null hire date.
- [ ] Lane 3. Salary-leak mutation. Run `cp -Rc "$WT" "$V/mutant" && rm "$V/mutant/.git"`, make the salary row of the copy's `advance-request.blade.php` print with no condition, then run `WT="$V/mutant" bash "$ENV/wt-run.sh" php artisan test --filter=PdfManagerAdvanceTest` and the copy's smoke for advance `female`. Save `lane-03-mutant-manager.png`. Pass when PHPUnit fails on the `SALARY_PHRASES` assertion, the smoke's `manager` run fails with an `Unexpected text in` line naming a salary phrase, the copy is deleted after, and `git -C "$WT" status --short` matches `$V/head.txt`.

**Verify, perf.** Tests alone are not sufficient verification. A PR is verified only when its unit, live, and perf boxes are all checked.

- [ ] Metric. The wall time of one smoke invocation, in seconds. Measure the leave `female` case at trunk and head, and the advance at both. Trunk renders the advance as two invocations (`advance-request` and `advance-request-no-pay`), and head renders one invocation with two runs, so the advance metric is trunk's sum against head's single time.
- [ ] Probe. Run `/usr/bin/time -p` around each smoke command at trunk (`bash "$N/trunk/scripts/smoke-hr-forms.sh"`) and at head with no goldens, interleaved trunk, head, trunk, head, trunk, head. Save every timing in `$V/perf.tsv`.
- [ ] Baseline. Record the trunk medians first. Step 3's closing measured about 5 s per form (STEP 3 NOTES `verify/close/perf.tsv`). The probe's own trunk median is the number the rule uses, and it goes into NOTES `env/README.md` for later slices.
- [ ] Rule. Fail when the head median for leave `female` exceeds the trunk median by more than 1.5 s, or when the head median for advance `female` exceeds the trunk sum by more than 1.5 s. Both thresholds are estimates until this box records the trunk numbers. Before acting on a failure, explain the number per the pstack `benchmark-checklist` skill.

**Review gate.** None. Slice 0 prints nothing new and is not review-gated. Gate 4.0 is approved, per the Program checklist.

### Slice 1. Build the advance request, both copies

**Files.**

- [ ] Edit `backend/app/Support/Localization/ArabicFormDate.php` and `backend/tests/Unit/ArabicFormDateTest.php` (step 2).
- [ ] Rewrite `backend/resources/views/pdf/advance-request.blade.php` (steps 1 and 2).
- [ ] Edit `backend/app/Modules/Pdf/Application/Types/AdvanceRequestPdf.php` and `backend/app/Modules/Pdf/Domain/PdfType.php` (steps 2 and 3).
- [ ] Edit `backend/tests/Feature/PdfApiTest.php`, `backend/tests/Feature/HrAdvanceRequestFormTest.php`, `backend/tests/Feature/PdfManagerAdvanceTest.php` and `backend/tests/Feature/HrFormViewsTest.php` (steps 2 and 3).
- [ ] Edit `backend/tests/Smoke/render-hr-form.php`, `scripts/smoke-hr-forms.sh` and `scripts/pdf-measure.py` (steps 2 and 3).
- [ ] Edit `backend/lang/ar/errors.php` and `backend/lang/en/errors.php`, only if a measured record limit falls below 255 (step 3).
- [ ] Edit `frontend/src/components/PdfPanel.tsx` and `frontend/src/components/PdfPanel.test.tsx` (step 3).
- [ ] Edit `backend/resources/views/pdf/page.blade.php` and the two Slice 0 components only for a Gate 4.1 loop.

**Build.**

- [ ] Step 1, no commit. Measure the fit first (spec sections 10 and 12, risk 1). The data shape is a draft advance view and a provisional `LIMITS` of 160, 300 and 255.
  - [ ] Draft the view from the wording table as Gate 4.0 approved it, render the `long` case on both runs as a scratch render, and write the fit report to `$N/verify/4.1/fit.md` with each render's page count, the white between the lowest word and the inner frame, and the base size.
  - [ ] Apply the stop rule. If the `long` render does not fit one A4 page with one line of room at the 16 pt base size with the provisional limits, the slice stops. The agent does not lower the base size, because the shell's `.fill` leader and the leave's leader rule assume 16 pt (`page.blade.php:40`, `pdf-measure.py:289-310`). The controller asks the owner in Arabic to choose between tighter limits and a layout change. If the render fits, the draft becomes the start of step 2.
- [ ] Step 2, in commit C1. Move the advance to version 2 (spec sections 3, 4, 5 and 9). The data shape is the version 2 snapshot of spec section 3 with `shows_pay` true exactly when the key `salary` exists.
  - [ ] Write these tests first. `ArabicFormDateTest::test_on_day_returns_the_weekday_and_the_date`. `PdfApiTest` pins version 2 for the advance and narrows the Plex test to the overtime. `HrAdvanceRequestFormTest::render()` keeps its second `handle()` call and asserts the wording per gender, each value in `<bdi>`, the dates, one `<img` and no «Loan». `PdfApiTest::test_a_version_1_advance_row_is_view_only_and_its_hr_copy_stays_hidden`, modelled on `test_a_version_1_leave_row_is_view_only` (`:243`) and `test_advance_rows_are_hidden_from_a_caller_without_pay` (`:388`), sets a ready HR copy and a ready manager copy to version 1, asserts `PdfType::AdvanceRequest->templateVersion()` is 2, then asserts that HR still downloads its own copy and the manager downloads theirs, that a failed version 1 manager copy lists no action and answers 409 to the manager's retry, and that the HR copy stays 404 to the manager on show, download and retry. It leaves approve out, because the advance is never signed. It is red before the bump, because version 1 is current then. `PdfManagerAdvanceTest` gains the day-laborer pair for «غير متاح», its HR pair now holds the Arabic label as the new view prints it, and `test_previous_advance_is_optional_and_prints_blank` asserts that neither «نعم» nor «لا» is marked. `test_view_refuses_a_snapshot_whose_copy_markers_disagree` covers both disagreeing pairs. `HrFormViewsTest` asserts that the advance view source never holds `shows_pay` or `showsPay`.
  - [ ] Build `ArabicFormDate::onDay()`, the view on `pdf.page` with `@php($paper = 'frame-logo')` and the rows of spec section 5, `AdvanceRequestPdf::view()` with the marker check and the view data, and `PdfType::templateVersion()` returning 2 for the advance. If the first render shows the year out of place inside one `<bdi>`, switch the date rows to the leave's pattern (spec section 12).
  - [ ] Write the advance phrases from the first real render, set `fonts='MarkaziText-Bold'` for the advance, and set the `check` constants from that render for the four advance cases.
  - [ ] Rerun the mutation on the new view in the working tree and do not keep it. Save the red runs under `$N/verify/4.1/step-2-mutant-{phpunit,smoke}.log`.
- [ ] Step 3, in commit C1. Set the printable limits (spec section 7). The data shape is `AdvanceRequestPdf::LIMITS`, keyed by snapshot key.
  - [ ] Write these tests first. `HrAdvanceRequestFormTest::test_the_form_fields_have_printable_limits`, and `test_a_record_value_over_its_limit_answers_422_with_no_row` only if a record limit falls below 255. `PdfPanel.test.tsx` changes its `SPEC` rows for the advance to the measured maxima.
  - [ ] Add the `long` case. Its amount is `999999999999.99`, the widest 2-decimal form of a `decimal(18, 6)` money column. Its salary has the same width with other digits, `888888888888.88`, so the salary pair checks the salary's own figure and the manager's copy does not trip on the amount. Its employee code is 2147483647, the largest `unsignedInteger` on PostgreSQL, set by a direct update after `EmployeeService::create`, which issues the code itself (`EmployeeService.php:128`). Keep the draft limits (160, 300 and 255). If `long` is not one page with one line of room on both runs, or `check` fails, the slice stops and the owner chooses, as in step 1. The agent never lowers a limit itself. Write each number and its render into `$N/verify/4.1/limits.md`.
  - [ ] Build `LIMITS`, `rules()` reading it, the record refusal and `errors.form_value_too_long` only if needed, and the advance's own job title field in `PdfPanel.tsx`.
- [ ] Commit C1. After the Slice 1 verifier reports clean, the controller commits steps 2 and 3 as ONE commit with `git add -- <every file of both lists>`. They do not separate by path, because both edit `AdvanceRequestPdf.php`, `HrAdvanceRequestFormTest.php` and `render-hr-form.php`. Each step keeps its own red and green logs. Evidence is the SHA in `decisions.tsv`.

**You see.**

- [ ] After step 1, `$N/verify/4.1/fit.md` states one page or the stop, with the render that proves it.
- [ ] After step 2, the advance `female` smoke exits 0 with both runs on one A4 page, `pdffonts` lists only `MarkaziText-Bold`, and `check` passes on both runs.
- [ ] After step 3, a job title one character over its limit answers 422, the vitest `SPEC` row shows the measured maxima, and `long` is one page on both runs.
- [ ] The measured layout rules hold on every advance render. The verifier writes each number into `$V/rules.txt`.
  - [ ] Every word box is inside the inner frame, and exactly one image stands inside the logo box with no word over it.
  - [ ] At least one line of white separates the lowest word from the inner frame.
  - [ ] On each `x-pdf.line` row there is no dot or at least five after a value, the last dot is on the rows' left edge within 0.1 pt, and the white from a value to its first dot is between 0.7 and 0.9 pt.
  - [ ] No two words of a row are closer than 1 pt, except a value and its leader.
  - [ ] Every hand date on the page stands in one column within 0.1 pt.

**Verify, unit.**

- [ ] Each step's new tests fail before its code and pass after it, saved under `$N/verify/4.1/step-<n>-{red,green}.log`.
- [ ] Run the HR-form subset, the full backend suite, pint, PHPStan and deptrac with the Slice 0 commands, then `cd "$WT/frontend" && npm run test`. Pass on the Slice 0 predicates, with `HrHtmlIdentityTest` passing unchanged and the frontend count at least the trunk count with 0 failed.

**Verify, live.** Five lanes on `opus high` at the PR head, per the boot recipe, run in sequence by the Slice 1 verifier. Here the PR head is the Slice 1 build in the working tree, before commit C1. `$V` is `$N/verify/4.1`, and a loop round's verifier writes over it, so it always holds the renders shown to the owner.

- [ ] Lane 1. Regression twins. Render every leave and certificate case and the overtime cases `female`, `male` and `empty`. Save `lane-01-leave-female-signed.png`. Pass when all 46 Step 3 twins are identical, the no-twin cases pass `check`, and every overtime invocation exits 0.
- [ ] Lane 2. Pay gate on both copies. Render advance `female`, `male`, `day-laborer` and `empty`. Save `lane-02-female-hr.png`, `lane-02-female-manager.png` and `lane-02-day-laborer-manager.png`. Pass when each smoke exits 0 with `check` passing on both runs, each gender's salary array is found only on `hr`, and `day-laborer` prints «غير متاح» with the label on `hr` and neither on `manager`.
- [ ] Lane 3. Salary-leak mutation on the new view, in a copy as in Slice 0 lane 3. Save `lane-03-mutant-manager.png`. Pass when `PdfManagerAdvanceTest` fails on the `SALARY_PHRASES` assertion, the smoke's `manager` run fails with an `Unexpected text in` line naming a salary phrase, and `git -C "$WT" status --short` matches `$V/head.txt`. A crash or any other red is not a pass.
- [ ] Lane 4. One-page fit and a repeatable render. Render advance `long`, then render advance `female` a second time and run `pdf-measure.py compare` between the two `hr` PDFs and between the two `manager` PDFs of `female`. Save `lane-04-long-hr.png`, `lane-04-long-manager.png` and `lane-04-repeat-hr-diff.png`. Pass when both `long` runs are one page with one line of room and pass `check`, the salary array is absent from the `long` manager run, and both repeat compares report identical within 0.10 pt and 0 pixels, so the render can serve as a golden.
- [ ] Lane 5. Measured layout rules. Measure every advance render of lanes 2 and 4 against the rules of **You see.**, and run `pdf-measure.py table` on the `empty` `hr` PDF. Save `lane-05-empty-hr.png` and `$V/rules.txt`. Pass when every rule holds with its number in `rules.txt`, each empty row's leader ends on the rows' left edge within 0.1 pt, and the table shows no filled circle on the «هل توجد سلفة سابقة؟» row.

**Verify, perf.**

- [ ] Metric. The wall time of one advance `female` invocation at head against trunk's sum of `advance-request` and `advance-request-no-pay`, and the wall time of one `pdf-measure.py check` on the `female` `hr` PDF. Probe with three interleaved `/usr/bin/time -p` runs at trunk and head as in Slice 0, and three timed `check` runs, saved in `$V/perf.tsv`. The baseline is the trunk sum, compared with the Slice 0 number in NOTES `env/README.md`. Fail when the head median exceeds the trunk sum by more than 1.5 s, or when the `check` median exceeds 2.0 s per PDF. Both thresholds are estimates from Step 3's numbers. Explain any failing number per `benchmark-checklist` before acting on it.

**Review gate.** The operator (the owner) reviews Slice 1 before Slice 2 starts. Gate 4.1.

- [ ] The Slice 1 build agent and the verifier each end their reply with one line on what looks wrong by eye against the company's framed forms (`docs/templates/نموذج انذار.docx` and `docs/templates/إذن تأخير.docx`) and the approved leave. The controller settles every answer before the gate, with a measurement or a fix round, and logs each in `decisions.tsv`.
- [ ] After its lanes pass, the verifier builds one HTML sheet per image with Arabic labels and takes a screenshot of it with the Chromium in `hrms-php`, as STEP 3 NOTES `gates/3.1-R/` did. It uses the renders it verified. The screenshots are saved as `$N/gates/4.1/4.1-<slug>.png`. They are `4.1-female-hr-manager.png` (HR's and the manager's copy of `female` side by side, so the owner sees the salary line on HR's copy only), `4.1-male-hr.png`, `4.1-day-laborer-hr-manager.png`, `4.1-empty-hr.png`, `4.1-long-hr.png` and `4.1-long-manager.png`. Each copy carries its `check` line. No company render and no approved render stands beside any copy, because none exists.
- [ ] Write the gate text in Arabic. Draft «لا يوجد لدى الشركة نموذج ورقي لطلب السلفة، لذلك لا توجد بجانب أي صورة نسخة مرجعية. كل صورة هي النموذج كما يطبعه النظام، ومعها نتيجة القياس. نسخة مدير الموقع لا تحمل سطر الراتب.»
- [ ] Send the images to the operator as files, with that text and one question, «هل تعتمد طلب السلفة كما في الصور؟». No video, because a PDF does not move. Stop and wait. Log the owner's word in `decisions.tsv`.
- [ ] On a change request, run one loop round per session (S4). A fresh build agent edits the view and the family block, a fresh verifier reruns Slice 1's checks and lanes and makes the images again, and the controller commits the fix by explicit path and sends the images.
- [ ] After «أعتمد», every run of each approved case becomes a golden, including the `male` and `empty` manager runs that the gate does not show. The twin flag is per case (`render-hr-form.php:126`), so the Slice 2 flip compares every run. Step 3 set the precedent, with 25 of its 46 goldens marked `not shown` (STEP 3 NOTES `baseline/approved/INDEX.tsv`, last column). A fresh goldens agent copies every run of each approved case from the renders of the verifier whose images the owner approved, `$N/verify/4.1/advance-request/<case>/<run>/unsigned.pdf`, to `$G4/advance-request/<case>/<run>/unsigned.pdf`. The commit column holds the SHA that committed that verified tree, C1 or the last Gate 4.1 fix commit. Each copy gets an `$G4/INDEX.tsv` row (form, case, run, file, commit, Chromium build, sha256, shown to the owner in). The file column holds `approved/advance-request/<case>/<run>/unsigned.pdf`, as Step 3's loop expects, and an unshown run says `not shown` in the last column. These are the advance goldens. The controller hands over to a new session.

### Slice 2. Build the overtime request

**Files.**

- [ ] Edit `backend/app/Modules/Pdf/Application/Types/OvertimeRequestPdf.php` and `backend/app/Modules/Pdf/Domain/PdfType.php` (steps 1 and 2).
- [ ] Rewrite `backend/resources/views/pdf/overtime-request.blade.php` (step 1).
- [ ] Edit `backend/tests/Feature/PdfApiTest.php` and `backend/tests/Feature/HrOvertimeRequestFormTest.php` (steps 1 and 2).
- [ ] Edit `backend/tests/Smoke/render-hr-form.php`, `scripts/smoke-hr-forms.sh` and `scripts/pdf-measure.py` (steps 0, 1 and 2).
- [ ] Edit `backend/lang/ar/errors.php` and `backend/lang/en/errors.php`, only if Slice 1 did not add the key and a measured record limit falls below 255 (step 2).
- [ ] Edit `frontend/src/components/PdfPanel.tsx` and `frontend/src/components/PdfPanel.test.tsx` (step 2).

**Build.**

- [ ] Step 0, in commit C2. Flip the advance cases whose renders the owner approved at Gate 4.1 to `'twin' => true` in `render-hr-form.php`. Evidence is the smoke comparing them against `$G4`.
- [ ] Step 1, in commit C2. Move the overtime to version 2 with the same parts as Slice 1 step 2 (spec sections 3 and 5). The data shape is the version 2 overtime snapshot of spec section 3.
  - [ ] Write these tests first. `PdfApiTest` pins version 2 for the overtime and deletes `test_advance_and_overtime_html_still_holds_plex_arabic`. `PdfApiTest::test_a_version_1_overtime_row_is_view_only`, modelled on `:243`, sets a ready overtime row to version 1, asserts `PdfType::OvertimeRequest->templateVersion()` is 2, then asserts that it still downloads, and that once failed it lists no action and answers 409 to retry. It leaves approve out, because the overtime is never signed, and it is red before the bump. `HrOvertimeRequestFormTest::render()` asserts the wording per gender, each value in `<bdi>`, the work date, the time «17:35», the duration words, one `<img` and no English label.
  - [ ] Build the view with the rows of spec section 5, the reason paragraph with whitespace collapsed, `OvertimeRequestPdf::view()` with the view data, and `PdfType::templateVersion()` returning 2 for every type.
  - [ ] Write the overtime phrases from the first real render, set `fonts='MarkaziText-Bold'` for the overtime, and set the `check` constants from that render for the three overtime cases.
- [ ] Step 2, in commit C2. Set the overtime's printable limits as in Slice 1 step 3, with the `long` case at the widest duration words. Write each number and its render into `$N/verify/4.2/limits.md`.
- [ ] Commit C2. After the Slice 2 verifier reports clean, the controller commits steps 0, 1 and 2 as ONE commit by explicit path. They do not separate by path, because all three edit `render-hr-form.php`. Evidence is the SHA in `decisions.tsv`.

**You see.**

- [ ] After step 0, the advance cases compare against their goldens and every one reports identical.
- [ ] After step 1, the overtime `female` smoke exits 0 on one A4 page, `pdffonts` lists only `MarkaziText-Bold`, and `check` passes.
- [ ] After step 2, `long` is one page with one line of room, and the vitest `SPEC` row shows the overtime's measured maxima.
- [ ] The measured layout rules of Slice 1 hold on every overtime render, each number in `$V/rules.txt`.

**Verify, unit.**

- [ ] Each step's new tests fail before its code and pass after it, saved under `$N/verify/4.2/step-<n>-{red,green}.log`.
- [ ] Run the HR-form subset, the full backend suite, pint, PHPStan, deptrac and `npm run test` with the Slice 0 and Slice 1 commands. Pass on the same predicates.

**Verify, live.** Three lanes on `opus high` at the PR head, per the boot recipe, run in sequence by the Slice 2 verifier. Here the PR head is the Slice 2 build in the working tree, before commit C2. `$V` is `$N/verify/4.2`, written over by each loop round as at Slice 1, and its goldens folder holds `$G3` and `$G4`.

- [ ] Lane 1. Regression twins and the pay gate. Render every leave and certificate case and every advance case, then render advance `female` once more with `HRMS_SMOKE_GOLDENS="$G3"`, which holds no advance twin. Save `lane-01-advance-female-manager.png` and `lane-01-missing-twin.txt`. Pass when all 46 Step 3 twins and every advance golden in `$G4/INDEX.tsv`, both copies included, are identical, and the last run exits 1 with `Approved twin missing`, so a flipped case cannot skip its compare.
- [ ] Lane 2. One-page fit and a repeatable render. Render overtime `long`, then render overtime `female` twice and compare the two PDFs. Save `lane-02-long.png` and `lane-02-repeat-diff.png`. Pass when `long` is one page with one line of room and passes `check`, and the repeat compare reports identical within 0.10 pt and 0 pixels.
- [ ] Lane 3. Measured layout rules. Render overtime `female`, `male` and `empty`, and list the fonts of every overtime render. Save `lane-03-female.png`, `$V/rules.txt` and `lane-03-fonts.txt`. Pass when each smoke exits 0 with `check` passing, every rule of Slice 1's **You see.** holds with its number in `rules.txt`, the empty department row's leader ends on the rows' left edge within 0.1 pt, and no overtime PDF embeds IBM Plex or DejaVu.

**Verify, perf.**

- [ ] Metric. The wall time of one overtime `female` invocation at head against trunk's `overtime-request`. Probe with three interleaved `/usr/bin/time -p` runs at trunk and head, saved in `$V/perf.tsv`. The baseline is the trunk median. Fail when the head median exceeds it by more than 1.5 s. The threshold is an estimate from Step 3's numbers. Explain any failing number per `benchmark-checklist` before acting on it.

**Review gate.** The operator (the owner) reviews Slice 2 before Slice 3 starts. Gate 4.2.

- [ ] The Slice 2 build agent and the verifier each end their reply with one line on what looks wrong by eye against the approved advance and the company's framed forms. The controller settles every answer before the gate and logs it.
- [ ] After its lanes pass, the verifier builds the sheets as at Gate 4.1 from the renders it verified, and saves each screenshot as `$N/gates/4.2/4.2-<slug>.png`. The screenshots are `4.2-female.png`, `4.2-male.png`, `4.2-empty.png` and `4.2-long.png`, each with its `check` line and nothing beside it, because no company paper exists.
- [ ] Send the images to the operator as files, with the Gate 4.1 text adapted to the overtime and one question, «هل تعتمد طلب العمل الإضافي كما في الصور؟». No video, because a PDF does not move. Stop and wait. Log the owner's word.
- [ ] On a change request, loop as at Gate 4.1, one round per session (S6). Every loop reruns lane 1, so the advance goldens stay identical.
- [ ] After «أعتمد», every run of each approved case becomes a golden, as at Gate 4.1, including any run the gate does not show. A fresh goldens agent copies them from the approved verifier's renders, `$N/verify/4.2/overtime-request/<case>/unsigned.pdf`, to `$G4/overtime-request/<case>/unsigned.pdf`. Each copy gets an `$G4/INDEX.tsv` row in the Gate 4.1 columns, with the SHA of C2 or the last Gate 4.2 fix commit in the commit column. The run column holds `.`, so the file stays in column 4 as `approved/overtime-request/<case>/unsigned.pdf`. The controller hands over to a new session.

### Slice 3. Remove the old layout and the Plex PDF fonts

**Files.**

- [ ] Delete `backend/resources/views/pdf/layout.blade.php` and `backend/resources/views/pdf/attendance-request-css.blade.php`.
- [ ] Delete `backend/resources/pdf/fonts/ibm-plex-sans-arabic-arabic-600-normal.woff2`, `backend/resources/pdf/fonts/ibm-plex-sans-arabic-arabic-700-normal.woff2` and `backend/resources/pdf/fonts/LICENSE-IBMPlexSansArabic.txt`.
- [ ] Edit `backend/app/Modules/Pdf/Application/RenderPdf.php` (`:105-106`) and `backend/app/Modules/Pdf/Application/Types/PdfDocument.php` (`:37`).
- [ ] Edit `backend/tests/Smoke/render-hr-form.php` for the overtime twin flip.

**Build.**

- [ ] Step 0, in commit C3. Flip the overtime cases the owner approved at Gate 4.2 to `'twin' => true`.
- [ ] Step 1, in commit C3. Delete and reword in this order, so no working state has a view or a renderer that points at a missing file.
  - [ ] Delete the two views. A pending version 1 row never reaches a deleted view, because `RenderPdf::html()` refuses it before `view()`.
  - [ ] Drop `font` and `boldFont` from `RenderPdf::html()`, then delete the two Plex woff2 files and their licence. The fonts never go first, because `FilePdfAssets::asset` throws on a missing file and all four forms would fail.
  - [ ] Reword `PdfDocument.php:37` to name `pdf.page`.
- [ ] Commit C3. After the Slice 3 verifier reports clean, the controller commits steps 0 and 1 as ONE commit with `git add -- <the paths above>`, which stages the deletions. If the commit is ever split, the views go first, and the fonts go with or after the `RenderPdf.php` edit. Evidence is the SHA in `decisions.tsv`.

**You see.**

- [ ] `git -C "$WT" grep -n "pdf\.layout\|attendance-request-css\|PlexArabic\|ibm-plex" -- backend scripts` prints nothing. The owner plan and the older specs keep the string, because history is not edited.
- [ ] `cd "$WT" && find backend scripts -path backend/vendor -prune -o -iname '*plex*' -print` prints nothing. It reads the files on disk, so it sees a Plex font or licence that `git grep` cannot, and it needs no staging. It skips `backend/vendor`, the git-ignored clone, where `sebastian/complexity` and `Multiplexing.php` match `*plex*`.
- [ ] `frontend/src/index.css` and `frontend/public/fonts/` are unchanged, because the web UI keeps IBM Plex.

**Verify, unit.**

- [ ] Run the HR-form subset, the full backend suite, pint, PHPStan and deptrac with the Slice 0 commands. Pass on the same predicates, with `HrHtmlIdentityTest` passing unchanged.

**Verify, live.** Three lanes on `opus high` at the PR head, per the boot recipe, run in sequence by the Slice 3 verifier. Here the PR head is the Slice 3 build in the working tree, before commit C3. `$V` is `$N/verify/s3`, and its goldens folder holds `$G3` and `$G4`.

- [ ] Lane 1. Regression twins and the pay gate. Render every case of all four forms with the goldens folder. Save `lane-01-advance-long-manager.png` and `lane-01-overtime-long.png`. Pass when all 46 Step 3 twins and every advance and overtime golden, both advance copies included, are identical, and `check` passes on the no-twin cases leave `sick`, `empty`, `leader-1` to `leader-4` and certificate `halves-full`.
- [ ] Lane 2. Plex guards. Run the two guard commands of **You see.**, list the fonts of every lane 1 render, and run `git -C "$WT" diff --stat origin/main -- frontend/src/index.css frontend/public/fonts`. Save `lane-02-guards.txt`. Pass when both guards print nothing, the leave lists only `MarkaziText-Bold` and `Carlito-Bold` and the other three forms list only `MarkaziText-Bold`, all embedded, and the web-font diff prints nothing.
- [ ] Lane 3. The smoke as the other developer runs it. Run every case of all four forms with no `HRMS_SMOKE_GOLDENS`. Save `lane-03-no-goldens.txt`. Pass when every invocation exits 0.

**Verify, perf.**

- [ ] Metric. The wall time of one leave `female` invocation and one advance `female` invocation, at trunk, at C2 and at head. Here C2 means the last commit before Slice 3, which is a Gate 4.2 fix commit if a loop ran. Export it with `mkdir -p "$N/c2" && git -C "$WT" archive <C2 SHA> | tar -x -C "$N/c2"` and the same `vendor` and `.env` copies. Probe with three interleaved `/usr/bin/time -p` runs at C2 and head, then at trunk, saved in `$V/perf.tsv`. Fail when a head median exceeds its C2 median by more than 0.5 s, because the removal deletes work and adds none, or when the Slice 0 and Slice 1 budgets against trunk fail. The 0.5 s threshold is an estimate. Explain any failing number per `benchmark-checklist` before acting on it.

**Review gate.** None. Slice 3 changes no printed form and is not review-gated. The owner hears the result in the Arabic closing report (spec section 13, item 6).

### Close the PR

- [ ] In S7, the Slice 3 verifier also runs the first closing checks on the tree it verified, which C3 commits unchanged, so the reviews read a checked tree. It adds `npm run test`, `npm run lint`, `npm run build` and `bash "$ENV/wt-run.sh" php artisan route:list --path=hr-form` to its Slice 3 checks, then runs the "all approved" loops of the next box. Save the logs under `$N/verify/close/`. Pass when each passes and the routes equal trunk's. Slice 3 lane 1 already renders every case with the goldens folder.
- [ ] Run the "all approved" loop of STEP 3 NOTES `baseline/BASELINE.md` section 6 twice, with `/usr/bin/python3 "$WT/scripts/pdf-measure.py"` in place of `"$B/measure.py"`. Run it once with `B="$S3/baseline"`, which reads `$G3/INDEX.tsv`, and once with `B="$N/baseline"`, which reads `$G4/INDEX.tsv`, each with `NEW="$N/verify/close"`. The loop reads `"$B/$f"` with `f` from column 4, so it needs the `approved/` prefix the Gate 4.1 and 4.2 rows carry. Pass when neither prints a `DIFF` line. Save the reports under `$N/verify/close/compare/`.
- [ ] In S8, one review agent runs, one after another, the repo's `code-review` skill against `origin/main` on both axes (standards and spec, in sequence rather than as parallel sub-agents, by the one-agent rule), the `security-review` skill over the branch, `ponytail:ponytail-review` over the diff and the pstack `no-comments` skill as a report only. The security review covers the pay gate, the manager's advance copy, the snapshot keys, the 422 refusals and the worker logs. The agent writes every finding to `$N/verify/review/findings.md`. The controller accepts or rejects each with a reason in `decisions.tsv`. One fresh fix agent takes every accepted finding, and a fresh verifier reruns what the fixes touch.
- [ ] Commit C4, docs only, by explicit path. The S8 fix agent writes it with the fixes.
  - [ ] `docs/hrms-module-plan.md`, a Step 4 status line after the Step 3 line (`:116`), naming this branch and the gates.
  - [ ] `backend/CLAUDE.md`, the smoke paragraph (`:17-20`). It names the `hr` and `manager` runs and says that `check` covers the advance and the overtime. The paragraph names neither `advance-request-no-pay` nor the Poppler overrides today, so nothing there is dropped.
  - [ ] Record in `decisions.tsv` that `docs/calculations.md` and `CONTEXT.md` need no change, because no formula and no glossary term changes. Evidence is `git grep -n` for the touched terms.
- [ ] In S9, after the last commit (every review fix round and C4), run a fresh closing verifier at the exact PR head SHA. It reruns every closing check above, the smoke of every case and both "all approved" loops, and saves its logs under `$N/verify/close-head/`. Pass when every check passes at that SHA.
- [ ] Update `CLAUDE_HANDOFF.md` for the next session, and never stage it.
- [ ] In S9, the final verifier writes the deploy note for the PR body from spec section 6. Drain the `pdf` queue before the deploy, run `docker compose restart worker-pdf` after it, run the read-only listing SQL of spec section 6 so HR can generate each listed form again, and count the employees over any record limit below 255. Run the listing once on a migrated throwaway database and save the output under `$N/verify/close/deploy-sql/`.
- [ ] Run **Opening a PR**. The S9 writer agent drafts the body in NOTES, and the controller pushes and opens the PR. The title is `feat(pdf): rebuild the advance and overtime requests in the company's framed style`. The body has the sections Why, What changed, Scope, Tradeoffs, Blast Radius and Verification, then the deploy note. Verification names the identical twins and goldens and the perf medians, and says that the compare output lives in the developer's notes, not in the repo. Write it with `technical-writing`, then `unslop`. Open it with `gh pr create --base main`, ready, and post the URL.
- [ ] Write the closing report to the owner in Arabic, with Slice 3's result, the deploy note in plain words, and what stays unproven.

**Merge.**

- [ ] The fresh closing verifier's clean report at the exact PR head SHA, with every lane, perf and closing box above checked. Any commit after it, a merge of `origin/main` included, gets a fresh closing verifier at the new head.
- [ ] The other developer's review threads are settled per `references/bugbot-triage.md`, each fix through a fresh build agent and a fresh verifier.
- [ ] No rebase. `git merge-tree --write-tree origin/main HEAD` reports no conflict, or `origin/main` is merged in with a merge commit and the closing checks pass again.
- [ ] The owner approves Step 4 in chat, and the PR merges with a merge commit.

## Close the program

- [ ] Every box above is checked with its evidence.
- [ ] Reply to the owner in Arabic with the PR link `https://github.com/mr-h12/smart-technology-HRMS/pull/<number>`, the results of Gates 4.0, 4.1 and 4.2, the deploy note, and what stays unproven (Appendix A).

## Appendix A. Prototype evidence

There is none. This plan comes from a planning-only session, which by the owner's order built, rendered and ran nothing (NOTES
`decisions.tsv`, row `2026-11-20T00:06:00Z`). No design has a render, so no claim about place or fit is measured. The Step 3
goldens prove only that the leave request and the certificate must not move.

These stay unproven until the box named beside each one runs.

| Unproven claim | The box that measures it |
|---|---|
| The advance fits one A4 page at the 16 pt base size | Slice 1 step 1, the fit measurement and its stop rule |
| `HrHtmlIdentityTest` is deterministic beyond the frozen clock | Slice 0 step 1, three runs before pinning |
| The guarded `frame-logo` block adds nothing to the leave and certificate HTML | Slice 0 step 3, then Slice 0 lane 1 |
| `onDay()` inside one `<bdi>` keeps the year at the left | Slice 1 step 2, the first real render |
| `x-pdf.line` puts the label at the right margin and the leader on the left edge | Slice 1 step 2, then Slice 1 lane 5 |
| Poppler extracts the Markazi salary label as one phrase | Slice 1 step 2, the phrases from the first render |
| The driver creates a day laborer with no salary and accepts a null hire date | Slice 0 lane 2 |
| The driver sets the employee code 2147483647 by a direct update after `create` | Slice 1 step 3, the `long` case |
| The Step 3 runner relies on none of the Poppler overrides | Slice 0 step 2 |
| `hrms-php` still runs Chromium 156.0.8078.79 | The boot recipe's renderer check |
| A render repeats exactly, so it can serve as a golden | Slice 1 lane 4 and Slice 2 lane 2 |
| How many version 1 rows and over-limit records the test server holds | The deploy note's listing and count, at deploy |

## Appendix B. Alternatives rejected

| Alternative | Why it lost |
|---|---|
| One shared request view fed by a row list built in PHP | It hides the layout behind a seven-kind row vocabulary that no other form uses, puts the copy difference in three places, and fits a letter-style advance only with an eighth kind. Per-form Blade reads top to bottom like the leave (spec section 11). |
| The logo and the CSS in each view | It needs no shell edit, but it rebuilds `attendance-request-css` inside two views and lets the two forms drift. The guarded shell block plus `HrHtmlIdentityTest` keeps the approved forms byte-identical. |
| Printable limits fixed in the spec | No render exists, so any number would be a guess. Each slice measures its limits from the `long` case, as Step 3 did. |
| The overtime first | The advance is denser and sets the family's base size and row gap. Built the other way, the advance could force a family change that moves an approved overtime golden. |
| One PR per form | The owner's rule is one PR for the step. Slice 3 deletes what both forms stopped using, so it belongs with them. |
| Slice 1 built to the draft table before Gate 4.0 | Four Gate 4.0 answers change the advance's row count or structure, so a fit measurement before them could be wasted. The spec (section 13, item 5) and this plan hold every box that prints wording until the owner answers. |
| A smaller base size when the advance does not fit | The shell's `.fill` leader and the leave's leader rule assume 16 pt, and "readable" is the owner's call. A no-fit stops Slice 1 for the owner. |
| Ten lane agents or ten VMs | One backend runner at a time and one agent at a time are the owner's rules, and the lanes share one Docker daemon. |
| Ten live lanes per slice | The owner asked on 2026-11-26 for fewer steps and fewer tokens. Each slice keeps the lanes that prove what no unit test proves, and folds the rest into them. The next table names each lane that was cut. |
| One session per program phase, with every agent in it | A long session re-reads the plan and fills its context. Nine short sessions of at most 3 agents each read only their own headings. |

Lanes cut on 2026-11-26. A lane not named here was folded whole into a kept lane of its slice.

| Cut lane | Why it is not needed |
|---|---|
| Slice 0 lane 1, trunk half | The head twins against the approved goldens are the regression proof. The trunk rerun now runs only when a twin differs, to tell the environment from the change. |
| Slice 1 lane 1, trunk half | It recorded that trunk's advance prints IBM Plex, which Step 3 and the spec already state, and no check reads the record. |
| Slice 1 lane 8, the IBM Plex `pdffonts` check on the overtime | `PdfApiTest` narrowed to the overtime in Slice 1 step 2 asserts the overtime HTML still holds IBM Plex. The overtime renders stay in lane 1. |
| Slice 2 lane 1, trunk half | Same reason as Slice 1 lane 1, for the overtime. |
| Slice 2 lane 9, fonts across all four forms | Slice 2 lane 3 lists the overtime fonts, and Slice 3 lane 2 lists every form's fonts on the final tree. |
| Slice 2 lane 10, every case with no goldens | Slice 3 lane 3 runs it on the final tree, which is the tree the other developer gets. |
| Slice 3 lane 1, trunk half | Same reason as Slice 0 lane 1. |
| Slice 3 lane 10, the default smoke | The default is one case, certificate `female` (`scripts/smoke-hr-forms.sh:6-8`, measured at `73ae470`), and Slice 3 lane 3 runs that case among every other with no goldens. Step 4 leaves the defaults unchanged. |

## Appendix C. Risks

| Risk | Lands in | What the owner of the slice watches |
|---|---|---|
| The advance does not fit one A4 page at 16 pt with the provisional limits | Slice 1 step 1 | The fit report and the stop rule. A no-fit goes to the owner, who chooses tighter limits or a layout change, never a silent smaller size. |
| `HrHtmlIdentityTest` fails at random and gets deleted | Slice 0 step 1 | The three runs before pinning. A varying byte is fixed in the fixture, never by loosening the test. |
| The family block moves an approved Step 3 form | Slice 0 step 3, every later slice | `HrHtmlIdentityTest` and the 46 twins in every slice's lanes. |
| A salary figure reaches the manager's copy | Slices 0 and 1 | `MANAGER_KEYS`, the `SALARY_PHRASES` absence test with its per-case HR pair, the coupled smoke arrays, and the mutation lanes that prove the guards turn red. |
| The overtime family change moves the approved advance | Slice 2 | Slice 2 lane 1 and every gate loop. |
| A flipped twin case skips its compare | Slices 2 and 3 | Slice 2 lane 1 and the two "all approved" loops at the close. |
| Chromium in `hrms-php` changes and moves glyphs | Every lane | The renderer check in the boot recipe. A rebuilt image stops the run. |
| The cloned `vendor` or `node_modules` goes stale | Any slice | The lock files stay unchanged. A step that needs a lock change stops and asks. |
| An old worker refuses every version 2 row after deploy | Deploy | The deploy note restarts `worker-pdf`. |
| Old version 1 rows lose Retry, and over-limit records answer 422 | Deploy | The listing SQL and the count in the deploy note. |
| The controller's context fills before a gate | Any slice | The 35% hand-over box and the hand-over after each gate. |
| A visible difference the owner did not approve | Gates 4.1 and 4.2 | It is a finding shown to the owner, never a silent choice. |

Known limits the spec accepts stay as spec section 12 lists them. The goldens are outside the repo, so the other developer
cannot rerun the pixel proof. Contrived values beyond the scenario set can still reach two pages.

## Appendix D. Links and reading list

- Spec. `docs/superpowers/specs/2026-11-20-uniform-hr-pdfs-step-4-design.md`, sections 10, 12, 13, 14 and 15 first.
- Wording. `docs/superpowers/specs/2026-11-20-hr-pdf-wording-tables-step-4.md`, approved at Gate 4.0 on 2026-11-26.
- Owner plan. `docs/superpowers/plans/2026-11-13-uniform-hr-pdfs.md`, Step 4 and decisions 4, 6, 8 and 9.
- Step 3, the form this plan mirrors. `docs/superpowers/specs/2026-11-18-uniform-hr-pdfs-step-3-restart-design.md` and `docs/superpowers/plans/2026-11-18-uniform-hr-pdfs-step-3-restart.md`.
- Company forms in the framed style. `docs/templates/نموذج انذار.docx` and `docs/templates/إذن تأخير.docx`.
- NOTES `/Users/yousefhasabo/Library/Application Support/Claude/side-session-notes/local_9fd59b2a-fa73-443f-a5b1-590cbc6f3451/step4/`. A session reads only the latest `HANDOVER-step-4-*.md` there, per the token rules. An agent opens `how.md`, `how-references.md` or `design/judgment.md` only when its brief names a line range.
- STEP 3 NOTES, read-only. `/Users/yousefhasabo/Library/Application Support/Claude/side-session-notes/local_4b561e1b-c82a-40a2-a11d-71b5443202a4/step3r/`. The environment agent reads `env/README.md`, and the closing verifier reads `baseline/BASELINE.md` section 6. The 46 goldens are in `baseline/approved/`.
- `how` ran as NOTES `how-old-forms.md`, `how-shell.md`, `how-references.md` and `how.md`. `architect` ran as two runners and a judge under NOTES `design/`. `interrogate` is not run, because the judge's cross-review settled the contested points and the spec records the rest as owner questions.
- The decision trail is NOTES `decisions.tsv`, one row per decision, kept local per `show-me-your-work`.
