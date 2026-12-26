// @ts-check
/**
 * LearnCheck exam-submit load smoke (PRODUCT-SPEC §17).
 *
 * Creates an isolated fixture course plus N fixture learners, prepares one
 * in-progress exam attempt per learner, then fires all submit requests at
 * once through the real HTTP API. Setup/teardown time is reported separately;
 * only the concurrent submit round trips are scored against the p95 budget.
 *
 * Defaults are the release-contract values: 500 learners, 500-way submit
 * concurrency, p95 < 2000ms. Use LRC_LOAD_USERS / LRC_LOAD_CONCURRENCY only
 * for local calibration; reduced-scale output is not release proof.
 *
 * Env: E2E_BASE, E2E_USER, E2E_PASS (authoring harness account).
 */
import http from 'node:http'
import { spawnSync } from 'node:child_process'
import { performance } from 'node:perf_hooks'
import { dirname, join } from 'node:path'
import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { acquireSharedInstanceLock, releaseSharedInstanceLock } from './shared-instance-lock.mjs'
import { execSync as __apx_exec } from 'node:child_process';
// argus SF-01: revoke app-passwords minted by this run (admin uid)
const __apxIds = () => ([...(__apx_exec('docker compose -f /home/alex/Development/nextcloud-dev/nextcloud/docker-compose.yml exec -T -u www-data nextcloud php occ user:auth-tokens:list admin', {encoding:'utf8'}).matchAll(/\|\s*(\d+)\s*\|/g))].map(m => +m[1]));
const __apxPre = new Set(__apxIds());
process.on('exit', () => { try { for (const i of __apxIds()) if (!__apxPre.has(i)) __apx_exec('docker compose -f /home/alex/Development/nextcloud-dev/nextcloud/docker-compose.yml exec -T -u www-data nextcloud php occ user:auth-tokens:delete admin ' + i); } catch {} });


const HERE = dirname(fileURLToPath(import.meta.url))
const COMPOSE_ROOT = join(HERE, '..', '..', '..', '..')

function loadDotEnv(filePath) {
	if (!existsSync(filePath)) return
	for (const line of readFileSync(filePath, 'utf8').split('\n')) {
		const trimmed = line.trim()
		if (trimmed === '' || trimmed.startsWith('#')) continue
		const eq = trimmed.indexOf('=')
		if (eq === -1) continue
		const key = trimmed.slice(0, eq).trim()
		let value = trimmed.slice(eq + 1).trim()
		if ((value.startsWith('"') && value.endsWith('"')) || (value.startsWith("'") && value.endsWith("'"))) value = value.slice(1, -1)
		if (process.env[key] === undefined) process.env[key] = value
	}
}

loadDotEnv(join(HERE, '.env'))
const base = new URL((process.env.E2E_BASE || process.env.BASE_URL || 'http://127.0.0.1:8081').replace(/\/$/, ''))
const authorUid = process.env.E2E_USER || ''
const authorPass = process.env.E2E_PASS || process.env.E2E_PASSWORD || ''
const userCount = Math.max(1, Number.parseInt(process.env.LRC_LOAD_USERS || '500', 10))
const submitConcurrency = Math.max(1, Number.parseInt(process.env.LRC_LOAD_CONCURRENCY || String(userCount), 10))
const setupConcurrency = Math.max(1, Number.parseInt(process.env.LRC_LOAD_SETUP_CONCURRENCY || '40', 10))
const provisionParallelism = Math.max(1, Number.parseInt(process.env.LRC_LOAD_PROVISION_PARALLELISM || '24', 10))
const p95BudgetMs = Math.max(1, Number.parseInt(process.env.LRC_LOAD_P95_BUDGET_MS || '2000', 10))
const requestTimeoutMs = Math.max(1000, Number.parseInt(process.env.LRC_LOAD_TIMEOUT_MS || '30000', 10))
const fixturePassword = `LrcLoad!${Math.random().toString(36).slice(2, 12)}9`
const composeProject = process.env.LRC_LOAD_COMPOSE_PROJECT || ''
const composeService = process.env.LRC_LOAD_COMPOSE_SERVICE || 'nextcloud'
const composeCwd = process.env.LRC_LOAD_COMPOSE_CWD || COMPOSE_ROOT
const composeEnvFile = process.env.LRC_LOAD_COMPOSE_ENV_FILE || ''
const composeFiles = (process.env.LRC_LOAD_COMPOSE_FILES || '').split(',').map((part) => part.trim()).filter(Boolean)
const skipInstanceLock = process.env.LRC_LOAD_SKIP_INSTANCE_LOCK === '1'
const skipFixtureCleanup = process.env.LRC_LOAD_SKIP_FIXTURE_CLEANUP === '1' || process.env.LRC_LOAD_SKIP_USER_CLEANUP === '1'
const markPrefix = (process.env.LRC_LOAD_MARK_PREFIX || 'lrcld').replace(/[^a-z0-9]/g, '').slice(0, 12) || 'lrcld'
const mark = `${markPrefix}${Date.now().toString(36)}${Math.random().toString(36).slice(2, 5)}`.replace(/[^a-z0-9]/g, '').slice(0, 18)

if (!authorUid || !authorPass) {
	throw new Error('E2E_USER and E2E_PASS are required')
}

function log(message) {
	process.stderr.write(`[load-smoke] ${message}\n`)
}

function basic(uid, pass) {
	return `Basic ${Buffer.from(`${uid}:${pass}`, 'utf8').toString('base64')}`
}

function apiPath(path) {
	const root = base.pathname.replace(/\/$/, '')
	return `${root}/apps/learncheck/api/v1${path}`
}

function requestJson({ method, path, body, uid = authorUid, pass = authorPass, agent }) {
	return new Promise((resolve) => {
		const started = performance.now()
		const payload = body === undefined ? null : Buffer.from(JSON.stringify(body), 'utf8')
		const headers = {
			Authorization: basic(uid, pass),
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
		}
		if (payload !== null) {
			headers['Content-Type'] = 'application/json'
			headers['Content-Length'] = String(payload.length)
		}
		const req = http.request({
			hostname: base.hostname,
			port: base.port || (base.protocol === 'https:' ? 443 : 80),
			path: apiPath(path),
			method,
			agent,
			headers,
		}, (res) => {
			const chunks = []
			res.on('data', (chunk) => chunks.push(chunk))
			res.on('end', () => {
				const text = Buffer.concat(chunks).toString('utf8')
				let json = null
				try {
					json = text === '' ? null : JSON.parse(text)
				} catch {
					// Keep the raw body in the result; non-JSON is a contract failure.
				}
				resolve({ status: res.statusCode || 0, json, text, ms: performance.now() - started })
			})
		})
		req.on('error', (error) => {
			resolve({ status: 0, json: null, text: String(error && error.message ? error.message : error), ms: performance.now() - started })
		})
		req.setTimeout(requestTimeoutMs, () => req.destroy(new Error(`request timeout after ${requestTimeoutMs}ms`)))
		req.end(payload)
	})
}

async function mapLimit(items, limit, worker) {
	const results = new Array(items.length)
	let next = 0
	async function lane() {
		while (next < items.length) {
			const index = next++
			results[index] = await worker(items[index], index)
		}
	}
	await Promise.all(Array.from({ length: Math.min(limit, items.length) }, lane))
	return results
}

function composeArgs(script, envEntries) {
	const args = ['compose']
	if (composeProject !== '') args.push('--project-name', composeProject)
	if (composeEnvFile !== '') args.push('--env-file', composeEnvFile)
	for (const file of composeFiles) args.push('-f', file)
	args.push('exec', '-T')
	for (const [key, value] of envEntries) args.push('-e', `${key}=${value}`)
	args.push('-u', 'www-data', composeService, 'bash', '-lc', script)
	return args
}

function bulkProvision(indices, parallelism = provisionParallelism) {
	const script = [
		`xargs -P${parallelism} -I{} sh -c '`,
		'OC_PASS="$LRC_LOAD_PASS" php occ user:add --password-from-env --display-name "Load ${LRC_LOAD_PREFIX}u{}" "${LRC_LOAD_PREFIX}u{}" >/dev/null 2>&1; crc=$?; ',
		'tok=""; trc=99; out=$(php occ user:auth-tokens:add --name load-smoke --no-interaction "${LRC_LOAD_PREFIX}u{}" 2>/dev/null); trc=$?; tok=$(printf "%s\\n" "$out" | awk "/^app password:/{getline; print}" | tail -n 1 | tr -d "\\r "); if [ -z "$tok" ]; then tok=$(printf "%s\\n" "$out" | tail -n 1 | tr -d "\\r "); fi; ',
		'echo "user:{}:$crc:$trc:$tok"',
		`'`,
	].join('')
	return spawnSync('docker', composeArgs(script, [
		['LRC_LOAD_PASS', fixturePassword],
		['LRC_LOAD_PREFIX', mark],
	]), {
		cwd: composeCwd,
		input: `${indices.join('\n')}\n`,
		encoding: 'utf8',
		timeout: 15 * 60 * 1000,
		maxBuffer: 16 * 1024 * 1024,
	})
}

function bulkDeleteUsers(indices) {
	const script = `xargs -P${provisionParallelism} -I{} sh -c 'php occ user:delete "\${LRC_LOAD_PREFIX}u{}" >/dev/null 2>&1; echo "delete:{}:\$?"'`
	return spawnSync('docker', composeArgs(script, [
		['LRC_LOAD_PREFIX', mark],
	]), {
		cwd: composeCwd,
		input: `${indices.join('\n')}\n`,
		encoding: 'utf8',
		timeout: 15 * 60 * 1000,
		maxBuffer: 4 * 1024 * 1024,
	})
}

function percentile(sorted, p) {
	if (sorted.length === 0) return null
	const index = Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1)
	return sorted[index]
}

async function main() {
	if (!skipInstanceLock) await acquireSharedInstanceLock('learncheck')
	const indices = Array.from({ length: userCount }, (_, i) => i + 1)
	const users = []
	let courseId = null
	let provisionRounds = 1
	let setupMs = 0
	let teardownMs = 0
	let submitSummary = null
	const cleanupErrors = []
	try {
		const setupStart = performance.now()
		log(`provisioning ${userCount} fixture learners (${mark}u*)`)
		const provisioned = bulkProvision(indices)
		if (provisioned.error) throw provisioned.error
		if (provisioned.status !== 0) {
			throw new Error(`fixture provisioning command rc=${provisioned.status}: ${(provisioned.stderr || 'no stderr').slice(0, 1000)}`)
		}
		const usable = () => users.filter(Boolean).length
		const absorbProvisioned = (stdout) => {
			for (const line of (stdout || '').trim().split('\n')) {
				const match = /^user:(\d+):(\d+):(\d+):(.*)$/.exec(line.trim())
				if (!match) continue
				const [, indexText, , tokenRc, tokenRaw] = match
				const index = Number.parseInt(indexText, 10)
				const token = tokenRaw.trim()
				if (tokenRc === '0' && token.length >= 32 && !token.includes(' ')) {
					users[index - 1] = { uid: `${mark}u${index}`, token }
				}
			}
		}
		absorbProvisioned(provisioned.stdout)
		while (usable() !== userCount && provisionRounds < 4) {
			const missing = indices.filter((index) => !users[index - 1])
			const retryParallelism = Math.max(1, Math.floor(provisionParallelism / (provisionRounds + 1)))
			log(`retrying ${missing.length} incomplete fixture learners (round ${provisionRounds + 1}, parallelism ${retryParallelism})`)
			const retried = bulkProvision(missing, retryParallelism)
			if (retried.error) throw retried.error
			if (retried.status === 0) absorbProvisioned(retried.stdout)
			provisionRounds++
		}
		if (usable() !== userCount) {
			throw new Error(`fixture provisioning incomplete after ${provisionRounds} rounds: ${usable()}/${userCount} learners usable`)
		}

		log('creating published exam fixture')
		const course = await requestJson({ method: 'POST', path: '/courses', body: { title: `${mark} load course`, description: 'isolated load smoke fixture', visibility: 'instance' } })
		if (course.status !== 201 && course.status !== 200) throw new Error(`course create failed HTTP ${course.status}: ${course.text.slice(0, 300)}`)
		courseId = Number(course.json.course.id)
		const publish = await requestJson({ method: 'PUT', path: `/courses/${courseId}`, body: { published: true } })
		if (publish.status !== 200) throw new Error(`course publish failed HTTP ${publish.status}: ${publish.text.slice(0, 300)}`)
		const pool = await requestJson({ method: 'POST', path: `/courses/${courseId}/pools`, body: { title: `${mark} exam pool` } })
		if (pool.status !== 201 && pool.status !== 200) throw new Error(`pool create failed HTTP ${pool.status}: ${pool.text.slice(0, 300)}`)
		const poolId = Number(pool.json.pool.id)
		const question = await requestJson({ method: 'POST', path: `/pools/${poolId}/questions`, body: {
			type: 'single',
			stem: `${mark} load question`,
			payload: { options: [
				{ id: 'a', text: 'Correct', correct: true },
				{ id: 'b', text: 'Wrong', correct: false },
			] },
		} })
		if (question.status !== 201 && question.status !== 200) throw new Error(`question create failed HTTP ${question.status}: ${question.text.slice(0, 300)}`)
		const questionId = Number(question.json.question.id)
		const module = await requestJson({ method: 'POST', path: `/courses/${courseId}/modules`, body: {
			title: `${mark} exam`,
			kind: 'exam',
			required: 1,
			payload: { pool_id: poolId, pass_percent: 0, question_count: 1, duration_minutes: 60 },
		} })
		if (module.status !== 201 && module.status !== 200) throw new Error(`module create failed HTTP ${module.status}: ${module.text.slice(0, 300)}`)
		const moduleId = Number(module.json.module.id)
		const blockingLesson = await requestJson({ method: 'POST', path: `/courses/${courseId}/modules`, body: {
			title: `${mark} incomplete cleanup-blocking lesson`,
			kind: 'lesson',
			required: 1,
			payload: { body_markdown: 'Intentionally incomplete so submit measurement does not issue completion proof rows.' },
		} })
		if (blockingLesson.status !== 201 && blockingLesson.status !== 200) throw new Error(`blocking lesson create failed HTTP ${blockingLesson.status}: ${blockingLesson.text.slice(0, 300)}`)

		log(`starting ${userCount} exam attempts (setup concurrency ${setupConcurrency})`)
		const attempts = await mapLimit(users, setupConcurrency, async (user, index) => {
			const started = await requestJson({ method: 'POST', path: `/modules/${moduleId}/attempts`, body: { request_id: `${mark}-start-${index}` }, uid: user.uid, pass: user.token })
			if ((started.status !== 201 && started.status !== 200) || !started.json?.attempt?.id) {
				throw new Error(`attempt start failed for ${user.uid}: HTTP ${started.status} ${started.text.slice(0, 160)}`)
			}
			return { user, attemptId: Number(started.json.attempt.id) }
		})

		log(`answering ${userCount} exam questions (setup concurrency ${setupConcurrency})`)
		await mapLimit(attempts, setupConcurrency, async ({ user, attemptId }, index) => {
			const answered = await requestJson({ method: 'POST', path: `/attempts/${attemptId}/responses`, body: {
				question_id: questionId,
				answer: 'a',
				client_uuid: `${mark}-answer-${index}`,
				elapsed_ms: 1500,
			}, uid: user.uid, pass: user.token })
			if (answered.status !== 200 && answered.status !== 201) {
				throw new Error(`answer failed for ${user.uid}: HTTP ${answered.status} ${answered.text.slice(0, 160)}`)
			}
		})
		setupMs = performance.now() - setupStart

		log(`firing ${userCount} concurrent submit requests`)
		const submitAgent = new http.Agent({ keepAlive: false, maxSockets: submitConcurrency, maxTotalSockets: submitConcurrency })
		const submitStarted = performance.now()
		const submitResults = await mapLimit(attempts, submitConcurrency, async ({ user, attemptId }) => {
			const result = await requestJson({ method: 'POST', path: `/attempts/${attemptId}/submit`, uid: user.uid, pass: user.token, agent: submitAgent })
			const submitted = result.status === 200 && result.json?.attempt?.submitted === true
			return { ...result, submitted }
		})
		const wallMs = performance.now() - submitStarted
		submitAgent.destroy()
		const latencies = submitResults.map((r) => r.ms).sort((a, b) => a - b)
		const statuses = {}
		for (const result of submitResults) statuses[String(result.status)] = (statuses[String(result.status)] || 0) + 1
		submitSummary = {
			count: submitResults.length,
			concurrency: submitConcurrency,
			successes: submitResults.filter((r) => r.submitted).length,
			failures: submitResults.filter((r) => !r.submitted).slice(0, 10).map((r) => ({ status: r.status, body: r.text.slice(0, 180) })),
			statuses,
			latency_ms: {
				min: latencies[0] ?? null,
				p50: percentile(latencies, 50),
				p95: percentile(latencies, 95),
				p99: percentile(latencies, 99),
				max: latencies[latencies.length - 1] ?? null,
			},
			wall_ms: wallMs,
		}
	} finally {
		const teardownStart = performance.now()
		if (!skipFixtureCleanup && users.filter(Boolean).length > 0) {
			log(`deleting ${users.filter(Boolean).length} fixture learners`)
			const deleted = bulkDeleteUsers(indices)
			if (deleted.error || deleted.status !== 0 || (deleted.stdout || '').split('\n').some((line) => /^delete:\d+:(?!0\b)/.test(line.trim()))) {
				cleanupErrors.push(`fixture user deletion incomplete: ${(deleted.stderr || deleted.stdout || deleted.error || '').toString().slice(0, 500)}`)
			}
		}
		if (!skipFixtureCleanup && courseId !== null) {
			const deletedCourse = await requestJson({ method: 'DELETE', path: `/courses/${courseId}` })
			if (deletedCourse.status !== 200 && deletedCourse.status !== 204 && deletedCourse.status !== 404) {
				cleanupErrors.push(`fixture course deletion failed HTTP ${deletedCourse.status}: ${deletedCourse.text.slice(0, 300)}`)
			}
		}
		teardownMs = performance.now() - teardownStart
		if (!skipInstanceLock) releaseSharedInstanceLock()
	}

	const pass = submitSummary !== null
		&& submitSummary.count === userCount
		&& submitSummary.successes === userCount
		&& submitSummary.latency_ms.p95 !== null
		&& submitSummary.latency_ms.p95 < p95BudgetMs
		&& cleanupErrors.length === 0
	const output = {
		contract: 'learncheck exam-submit load smoke PRODUCT-SPEC §17',
		scale: { users: userCount, submit_concurrency: submitConcurrency, release_contract_users: 500 },
		budgets: { submit_p95_ms_lt: p95BudgetMs },
		fixture: {
			mark,
			provision_rounds: provisionRounds,
			cleanup_errors: cleanupErrors,
			cleanup_mode: skipFixtureCleanup ? 'outer-isolated-stack-destroys-fixtures' : 'fixture-users-and-course-deleted',
		},
		setup_ms: setupMs,
		teardown_ms: teardownMs,
		submit: submitSummary,
		pass,
	}
	process.stdout.write(`${JSON.stringify(output, null, 2)}\n`)
	process.exit(pass ? 0 : 2)
}

main().catch(async (error) => {
	if (!skipInstanceLock) releaseSharedInstanceLock()
	process.stderr.write(`[load-smoke] fatal: ${error && error.stack ? error.stack : error}\n`)
	process.exit(1)
})
