#!/usr/bin/env node
/**
 * Reads a smoke report (JSON, the last line of stdin) and fails unless every check passed and the
 * runtime line contains the expected text: `node check-report.mjs <label> <expected runtime text>`.
 */
const [label, expected] = process.argv.slice(2);
let input = '';
for await (const chunk of process.stdin) input += chunk;

let report;
try {
  report = JSON.parse(input.trim().split('\n').pop());
} catch {
  console.error(`✗ ${label}: not a report:\n${input.slice(0, 3000)}`);
  process.exit(1);
}

for (const c of report.checks) {
  console.log(`  ${c.ok ? '✓' : '✗'} ${c.name}${c.ok ? (c.detail ? ` (${typeof c.detail === 'string' ? c.detail : JSON.stringify(c.detail)})` : '') : `: ${c.error}`}`);
}
const onRuntime = typeof report.runtime === 'string' && report.runtime.includes(expected);
if (!report.ok || !onRuntime) {
  console.error(`✗ ${label}: ${report.ok ? `ran on "${report.runtime}", expected "${expected}"` : 'a check failed'}`);
  process.exit(1);
}
console.log(`✓ ${label}: proofage/php-sdk ${report.sdk} on ${report.runtime}, ${report.checks.length} checks`);
