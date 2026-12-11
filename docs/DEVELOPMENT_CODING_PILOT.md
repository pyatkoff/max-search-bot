# DEVELOPMENT: source-only coding pilot

Status: preparation candidate, not installed or authorized to dispatch. No cron, queue schema, existing workers, release gates, workflows, or production paths are changed. This adapter does not replace the authority and receipt contracts in DEVELOPMENT_WORK_QUEUE.md.

The existing authenticated DEVELOPMENT dispatcher must bind one genuine ready task, its exact immutable input and acceptance contract, an exclusive original claim/run, a verified coding executor, and a finite approved provider budget before invocation. It must not pass historical task metadata as authorization. No automatic replay after missing/ambiguous results.

A dedicated disposable DEV Linux sandbox is a mandatory external prerequisite: clean Git checkout pinned to the reviewed SHA, no remotes or production/customer data, no APP/SSH/GitHub write credentials, no shared production filesystem, constrained processes/network/resources, pinned Codex binary and authorized dedicated authentication. The CLI flag is NOT evidence of isolation or authority. The outer trusted supervisor must independently enforce those boundaries, including descendant lifetime and private output retention. The agent and its tests are untrusted; local diff/status checks and a receipt produced within that sandbox do not prove containment or acceptance. The independent reviewer must verify and apply the exact patch to a separate clean checkout, derive the tree independently, run the approved tests, and bind the actual original execution to the existing DEVELOPMENT receipt mechanism. Raw agent traces and specs remain private; do not commit them or customer context.

The input spec is a UTF-8 JSON object with task_id, base_sha (40 lowercase hex), allowed_paths (1–8 exact existing regular source files in docs/, services/, manager3/, tests/), prompt, and test_argv (one permitted interpreter and one existing test file not editable by the task). The caller supplies the approved SHA-256 of the entire spec. The pilot refuses new files, deletions, renames, mode changes, external paths and moved HEAD. It returns a private candidate.patch, candidate tree, trace hash, test exit code and source-only receipt. A successful local receipt is only candidate_for_review. Even terminal_blocked is a proposed outcome for the canonical controller, not permission to clear the original claim. Existing #1122 publisher and full applicable integration CI remain mandatory.

Use only after independent review and approval of the isolated executor, identity and budget. No model selection, credentials or new spend is authorized by this source. Codex CLI noninteractive usage: https://developers.openai.com/blog/eval-skills and https://developers.openai.com/blog/codex-as-a-platform . No extra model call when idle. Existing minute cron remains unchanged; do not invoke the worker from the APP PHP process. Wire a supported original worker route only after one genuine authorized pilot can demonstrate dispatch, actual model/tool execution, source artifact, independent review, canonical terminal and next ordinary pending.

Offline fixture command: PYTHONPATH=tools python3 -m unittest discover -s tests -p test_development_coding_pilot.py

Local preparation evidence: 16/16 tests passed (including real subprocess, real focused test and Git tree comparison) in a temporary Git repository. The model executable was simulated. The actual Codex CLI/authentication and end-to-end queue dispatch have NOT run. Runner blob de3724b079616a095b81f9d5f80acbcdb60a4094, tests blob 97fe9b2cad508fa41df0431ebe93e285a1c3beb8. No CI or production proof is implied.

## Independent source verification

The separate development_coding_review.py helper checks a hash-pinned producer
receipt and patch against the approved spec, applies the patch to an independent
scratch index, verifies the complete changed-path/mode set and derived tree, and
repeats the approved focused test in a separate disposable DEV checkout. The
review cannot change the approved acceptance script. It retains distinct original
producer and reviewer run identifiers, patch/receipt/test digests, and a
source_verified/source_rejected/unknown observation. A matching string supplied
as a run identifier is not proof of an authentic run. The trusted external
controller must verify both actual run identities, containment, authorized
claim, artifact transfer and complete original evidence before canonical acceptance.
This helper never calls a model, claims queue work, marks a task accepted,
creates a commit, pushes or releases anything. Its result has queue_accepted
and release_authority both false. A failed or unknown result does not authorize
a retry or release of an original claim.

Run both offline suites: PYTHONPATH=tools python3 -m unittest discover -s tests -p 'test_development_coding_*.py'

Preparation evidence: original producer 16/16, separate verifier 13/13 (29
total) passed in local Python/Git fixtures including two distinct temporary
repositories, real subprocess test, mismatching tree/path, altered receipt,
same run, unknown, existing output, negative test and mutation during test.
The producer model process was simulated. The actual hosted/isolated executor,
credential, budget, native route, live DEV claim and canonical completion are
still unverified. No live dispatch, CI, cron or production change is authorized
by this source. Before first real invocation obtain a dedicated isolated DEV
executor and a scoped authorized model access/budget; keep the trusted dispatcher
and publication credentials outside the candidate sandbox. A live pilot must
prove actual work on an admitted task, not manufacture a pending event.
