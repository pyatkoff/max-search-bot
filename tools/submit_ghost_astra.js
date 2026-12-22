// Private quality task adapter for functions.exec. Verify this file's pinned digest before use.
// Default: independent grades only. Explicit ghost-analysis-v1: anonymized explanations and advice.
(async function submitGhostAstra(tools, ratings, kind) {
    'use strict';
    const repository = 'pyatkoff/max-search-bot';
    const path = 'repos/' + repository;
    const workflow = 'setup-ghost-review-team.yml';
    const actions = path + '/actions/workflows/' + workflow;
    const requireThat = (ok, code) => { if (!ok) throw Error(code); };
    const number = n => Number.isSafeInteger(n) && n > 0;
    const hex = s => typeof s === 'string' && /^[0-9a-f]{64}$/.test(s);
    const issue = ['context','missed','repeat','facts','promise','contact','handoff','step','style','other'];
    const analysis = kind === 'ghost-analysis-v1';
    const clean = (s,min,max) => typeof s === 'string' && s === s.trim() && s.length <= max*2 &&
        [...s].length >= min && [...s].length <= max && /[а-яё]/iu.test(s) &&
        !/[\p{C}\p{Zl}\p{Zp}<>@]|https?:|www\.|\d(?:[\s()+.‑–—-]*\d){6}/iu.test(s);
    requireThat(kind === undefined || analysis, 'invalid_kind');
    requireThat(Array.isArray(ratings) && ratings.length > 0 && ratings.length <= (analysis ? 25 : 175), 'invalid_size');
    for (const row of ratings) {
        requireThat(Array.isArray(row) && row.length === (analysis ? 7 : 5) && hex(row[0]) && hex(row[1]) && hex(row[2]), 'invalid_binding');
        if (analysis) {
            requireThat(hex(row[3]) && ['ok','minor','major','critical','insufficient'].includes(row[4]) &&
                clean(row[5],8,550) && clean(row[6],5,350), 'invalid_analysis');
            continue;
        }
        const ok = row[3] === 'ok' && row[4] === 'none';
        const unknown = row[3] === 'insufficient' && row[4] === 'evidence';
        requireThat(ok || unknown || (['minor','major','critical'].includes(row[3]) && issue.includes(row[4])), 'invalid_grade');
    }
    const local = async (cmd) => {
        const r = await tools.exec_command({cmd, yield_time_ms: 25000, max_output_tokens: 80000});
        requireThat(r.exit_code === 0, 'local_operation_failed');
        return r.output.trim();
    };
    const get = async (endpoint, jq) => {
        const value = await local("gh api '" + path + "/" + endpoint + "' --jq '" + jq + "'");
        try { return JSON.parse(value); } catch { throw Error('unverified_metadata'); }
    };
    const ready = async () => {
        const owner = await get('issues/comments/6930365076','{id:.user.id,body}');
        requireThat(owner.id === 226193297 && owner.body.endsWith('выпуск свободен'), 'release_busy');
        const main = await get('git/ref/heads/main','{sha:.object.sha}');
        requireThat(typeof main.sha === 'string' && /^[0-9a-f]{40}$/.test(main.sha), 'missing_main');
        return main.sha;
    };
    const sha = await ready();
    const recent = () => get('actions/workflows/' + workflow + '/runs?event=workflow_dispatch&branch=main&per_page=20',
        '[.workflow_runs[]|{id,actor:.actor.id,run_attempt,head_sha,status,conclusion,path}]');
    const dispatch = async (operation, ciphertext) => {
        const prior = await recent();
        requireThat(prior.every(x => x.status === 'completed') && await ready() === sha, 'busy_or_changed');
        const inputs = {operation, expected_application_sha:sha};
        if (ciphertext) inputs.encrypted_envelope = ciphertext;
        const request = JSON.stringify({ref:'main',inputs});
        requireThat(!request.includes("'"), 'invalid_request');
        // A missing dispatch response or unexpected concurrent run never triggers a retry.
        await local("printf '%s' '" + request + "' | gh api --method POST " + actions + "/dispatches --input -");
        for (let i=0; i<36; i++) {
            await new Promise(resolve => setTimeout(resolve, 8000));
            const runs = (await recent()).filter(x => !prior.some(y => x.id === y.id));
            if (!runs.length) continue;
            const r = runs[0];
            requireThat(runs.length === 1 && number(r.id) && r.actor === 226193297 && r.run_attempt === 1 &&
                r.head_sha === sha && r.path === '.github/workflows/' + workflow, 'unexpected_run');
            if (r.status !== 'completed') continue;
            requireThat(r.conclusion === 'success', 'workflow_incomplete');
            const jobs = await get('actions/runs/' + r.id + '/attempts/1/jobs?per_page=100',
                '{total_count,jobs:[.jobs[]|{id,name,head_sha,run_id,run_attempt,conclusion}]}');
            const job = jobs.jobs.find(j => j.name === 'setup');
            requireThat(jobs.total_count === 2 && jobs.jobs.length === 2 && job && number(job.id) &&
                jobs.jobs.every(j => j.run_id === r.id && j.run_attempt === 1 &&
                    j.head_sha === sha && j.conclusion === 'success'), 'unexpected_job');
            const log = await tools.mcp__codex_apps__github_fetch_workflow_job_logs({repo_full_name:repository,job_id:job.id});
            const lines = (log.structuredContent?.content || '').split('\n')
                .map(s => s.trim().replace(/^\d{4}-\d\d-\d\dT[0-9:.]+Z\s*/,'')).filter(s => s.startsWith('{"ok":'));
            requireThat(lines.length === 1 && lines[0].length <= 1024, 'missing_receipt');
            let receipt;
            try { receipt = JSON.parse(lines[0]); } catch { throw Error('invalid_receipt'); }
            requireThat(receipt.ok === true, 'unknown_outcome');
            return receipt;
        }
        throw Error('unconfirmed_run');
    };

    const batch = await local("python3 -I -c 'import secrets; print(secrets.token_hex(16))'");
    requireThat(/^[a-f0-9]{32}$/.test(batch), 'invalid_batch');
    const packet = JSON.stringify(analysis ? {sha,batch,kind,analyses:ratings} :
        {sha,batch,model:'gpt-6.3-astra',rubric:'ghost-v1',ratings});
    // functions.exec has no Buffer. Only hex-encoded UTF-8 bytes enter the local Python source.
    const encoded = encodeURIComponent(packet).replace(/%([0-9A-F]{2})|./g,
        (c, byte) => byte || c.charCodeAt(0).toString(16).padStart(2,'0'));
    const bytes = encoded.length / 2;
    requireThat(/^[a-f0-9]+$/i.test(encoded) && bytes <= 44952, 'invalid_packet');
    const key = await dispatch('astra_prepare');
    const now = (await tools.clock__curr_time({})).current_time;
    requireThat(key.state === 'prepared' && typeof key.public_key === 'string' && /^[A-Za-z0-9+/]{43}=$/.test(key.public_key) &&
        Date.parse(key.setup_until) - Date.parse(now) >= 90000, 'key_unavailable');
    const box = await local("python3 -I - <<'PY'\n" +
        "import ctypes, ctypes.util, base64\n" +
        "lib=ctypes.CDLL(ctypes.util.find_library('sodium'))\n" +
        "if lib.sodium_init()<0: raise SystemExit(1)\n" +
        "key=base64.b64decode('" + key.public_key + "',validate=True)\n" +
        "data=bytes.fromhex('" + encoded + "')\n" +
        "buf=ctypes.create_string_buffer(len(data)+48)\n" +
        "if len(key)!=32 or lib.crypto_box_seal(buf,data,ctypes.c_ulonglong(len(data)),key)!=0: raise SystemExit(1)\n" +
        "print(base64.b64encode(buf.raw).decode())\nPY");
    requireThat(/^[a-zA-Z0-9+/]+={0,2}$/.test(box) && box.length === 4*Math.ceil((bytes+48)/3), 'seal_failed');
    // Read the application receipt even if the reply to apply is lost.
    try { await dispatch('astra_apply',box); } catch { /* never repeat apply */ }
    const result = await dispatch('astra_status');
    requireThat(result.state === 'status' && result.last_batch === batch, 'unconfirmed_batch');
    const fields = ['inserted','duplicates','rejected','conflicts','total','shared','differing'];
    requireThat(fields.every(k => Number.isSafeInteger(result[k]) && result[k] >= 0 && result[k] <= 10000000) &&
        fields.slice(0,4).reduce((n,k) => n + result[k], 0) === ratings.length, 'invalid_counters');
    return Object.fromEntries(fields.map(k => [k,result[k]]));
})
