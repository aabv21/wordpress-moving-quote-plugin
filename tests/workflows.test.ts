import { readFileSync } from 'node:fs';
import { basename } from 'node:path';
import { describe, expect, it } from 'vitest';
import { checkWorkflow } from '../scripts/check-workflows.ts';
import { buildWorkflows } from '../scripts/lib/build.ts';
import { listJsonFiles } from '../scripts/lib/list-json-files.ts';
import { CODE_NODES, CREDENTIALS } from '../scripts/lib/manifest.ts';
import { SHEET_HEADERS } from '../src/nodes/map-lead.ts';
import type { WorkflowJson, WorkflowNode } from '../scripts/lib/workflow-types.ts';

// Tests the committed JSON, so a workflow landing without its manifest entries fails here.
const credentialIds = new Set(CREDENTIALS.map((c) => c.id));

function readWorkflow(path: string): WorkflowJson {
  return JSON.parse(readFileSync(path, 'utf8')) as WorkflowJson;
}

function node(wf: WorkflowJson, name: string): WorkflowNode {
  const found = wf.nodes.find((n) => n.name === name);
  if (!found) throw new Error(`node ${name} not found`);
  return found;
}

function allNodesOfType(type: string): { file: string; node: WorkflowNode }[] {
  const matches: { file: string; node: WorkflowNode }[] = [];
  for (const path of listJsonFiles('workflows')) {
    const wf = readWorkflow(path);
    for (const n of wf.nodes) {
      if (n.type === type) matches.push({ file: basename(path), node: n });
    }
  }
  return matches;
}

it('workflows/ is not empty, so the checks below cover something', () => {
  expect(listJsonFiles('workflows').length).toBeGreaterThan(0);
});

it('every file in workflows/ passes the hygiene check', () => {
  for (const path of listJsonFiles('workflows')) {
    const wf = JSON.parse(readFileSync(path, 'utf8')) as WorkflowJson;
    expect(checkWorkflow(wf, { file: basename(path), credentialIds, codeNodes: CODE_NODES }), path).toEqual([]);
  }
});
it('every node id is unique within its workflow, so n8n accepts the import', () => {
  for (const path of listJsonFiles('workflows')) {
    const ids = readWorkflow(path).nodes.map((n) => n.id);
    expect(ids.filter((id, i) => ids.indexOf(id) !== i), basename(path)).toEqual([]);
  }
});

it('every Code node in workflows/ matches its committed manifest source', async () => {
  expect((await buildWorkflows({ check: true, workflowsDir: 'workflows', entries: CODE_NODES })).drifted).toEqual([]);
});

it('every workflow in workflows/ pins settings.saveManualExecutions to false, so a manual run from the editor is never stored either', () => {
  for (const path of listJsonFiles('workflows')) {
    const wf = readWorkflow(path);
    expect((wf.settings as { saveManualExecutions?: boolean }).saveManualExecutions, basename(path)).toBe(false);
  }
});

it('every Postgres node across workflows/ is pinned at typeVersion 2.8', () => {
  const matches = allNodesOfType('n8n-nodes-base.postgres');
  expect(matches.length).toBeGreaterThan(0);
  for (const { file, node: n } of matches) {
    expect(n.typeVersion, `${file} › ${n.name}`).toBe(2.8);
  }
});

it('no Execute Workflow node anywhere in workflows/ sets retryOnFail', () => {
  for (const { file, node: n } of allNodesOfType('n8n-nodes-base.executeWorkflow')) {
    expect(n.retryOnFail, `${file} › ${n.name}`).not.toBe(true);
  }
});

it('every Google Sheets and Gmail node across workflows/ retries 3 times with a 1000 ms wait', () => {
  const matches = [...allNodesOfType('n8n-nodes-base.googleSheets'), ...allNodesOfType('n8n-nodes-base.gmail')];
  expect(matches.length).toBeGreaterThan(0);
  for (const { file, node: n } of matches) {
    expect(n.retryOnFail, `${file} › ${n.name}`).toBe(true);
    expect(n.maxTries, `${file} › ${n.name}`).toBe(3);
    expect(n.waitBetweenTries, `${file} › ${n.name}`).toBe(1000);
  }
});

it('no Gmail node across workflows/ sets options.senderName on a send-only-scoped credential', () => {
  // options.senderName makes n8n's Gmail node call GET users/me/profile, which gmail.send alone
  // doesn't authorize (checked against 2.45.7).
  const matches = allNodesOfType('n8n-nodes-base.gmail');
  expect(matches.length).toBeGreaterThan(0);
  for (const { file, node: n } of matches) {
    const options = n.parameters.options as { senderName?: unknown } | undefined;
    expect(options?.senderName, `${file} › ${n.name}`).toBeUndefined();
  }
});

describe('checkWorkflow: Gmail senderName vs a send-only credential', () => {
  const sendOnlyCredential = {
    id: 'credSendOnly01',
    name: 'Send-only Gmail',
    type: 'gmailOAuth2',
    env: [],
    data: () => ({ customScopes: true, enabledScopes: 'https://www.googleapis.com/auth/gmail.send' }),
  };
  const broadCredential = {
    id: 'credBroad00001',
    name: 'Broad Gmail',
    type: 'gmailOAuth2',
    env: [],
    data: () => ({}),
  };
  const baseWorkflow = {
    id: 'wfTest00000001',
    name: 'Test',
    nodes: [] as WorkflowNode[],
    connections: {},
    settings: { executionOrder: 'v1', timezone: 'America/Bogota', callerPolicy: 'workflowsFromSameOwner', errorWorkflow: 'cvbErrorHandler1' },
  };
  const gmailNode = (credentialId: string, senderName?: string): WorkflowNode => ({
    id: 'nodeGmail0000001',
    name: 'Email team',
    type: 'n8n-nodes-base.gmail',
    typeVersion: 2.2,
    position: [0, 0],
    retryOnFail: true,
    maxTries: 3,
    waitBetweenTries: 1000,
    parameters: {
      resource: 'message',
      operation: 'send',
      sendTo: 'a@example.com',
      subject: 'x',
      emailType: 'text',
      message: 'x',
      options: senderName === undefined ? { appendAttribution: false } : { appendAttribution: false, senderName },
    },
    credentials: { gmailOAuth2: { id: credentialId, name: 'Gmail' } },
  });
  const opts = (creds: typeof CREDENTIALS) => ({
    file: 'test.json',
    credentialIds: new Set(creds.map((c) => c.id)),
    codeNodes: CODE_NODES,
    credentials: creds,
  });

  it('fails when a Gmail node sets options.senderName while its credential is send-only', () => {
    const wf = { ...baseWorkflow, nodes: [gmailNode('credSendOnly01', '={{ $json.sender_name }}')] } as unknown as WorkflowJson;
    const errors = checkWorkflow(wf, opts([sendOnlyCredential]));
    expect(errors.some((e) => e.includes('senderName'))).toBe(true);
  });

  it('passes when a Gmail node sets options.senderName on a broader-scoped credential', () => {
    const wf = { ...baseWorkflow, nodes: [gmailNode('credBroad00001', '={{ $json.sender_name }}')] } as unknown as WorkflowJson;
    const errors = checkWorkflow(wf, opts([broadCredential]));
    expect(errors.some((e) => e.includes('senderName'))).toBe(false);
  });

  it('passes when a Gmail node on a send-only credential leaves senderName unset', () => {
    const wf = { ...baseWorkflow, nodes: [gmailNode('credSendOnly01')] } as unknown as WorkflowJson;
    const errors = checkWorkflow(wf, opts([sendOnlyCredential]));
    expect(errors.some((e) => e.includes('senderName'))).toBe(false);
  });
});

it('no workflow in workflows/ anchors a cross-node reference with .item', () => {
  for (const path of listJsonFiles('workflows')) {
    const wf = readWorkflow(path);
    for (const n of wf.nodes) {
      const serialized = JSON.stringify(n.parameters);
      expect(serialized, `${basename(path)} › ${n.name}`).not.toMatch(/\$\([^)]*\)\.item\b/);
    }
  }
});

describe('lead-intake.json', () => {
  const wf = readWorkflow('workflows/lead-intake.json');

  it('pins settings.saveDataSuccessExecution to none, so a successful run is soft-deleted for the next hard-delete cycle rather than kept until EXECUTIONS_DATA_MAX_AGE', () => {
    expect((wf.settings as { saveDataSuccessExecution?: string }).saveDataSuccessExecution).toBe('none');
  });

  it('pins "Receive lead"\'s parameters and its JWT credential', () => {
    const n = node(wf, 'Receive lead');
    expect(n.typeVersion).toBe(2.2);
    expect(n.parameters).toMatchObject({
      httpMethod: 'POST',
      path: 'moving-quote/leads',
      authentication: 'jwtAuth',
      responseMode: 'responseNode',
      options: { rawBody: true },
    });
    expect(n.credentials?.jwtAuth?.id).toBe('cvbCredLeadJwt01');
    expect(n.webhookId).toBe('3b0e6f0a-8f5e-4c2b-9d71-5a2c4e8b1f90');
  });

  it('pins "Hash raw body"\'s parameters, tolerant of UI-dropped defaults', () => {
    const n = node(wf, 'Hash raw body');
    const p = n.parameters as { action?: string; type?: string; binaryData?: boolean; binaryPropertyName?: string; dataPropertyName?: string; encoding?: string };
    expect(p.action).toBe('hash');
    expect(p.type ?? 'SHA256').toBe('SHA256');
    expect(p.binaryData).toBe(true);
    expect(p.binaryPropertyName ?? 'data').toBe('data');
    expect(p.dataPropertyName).toBe('body_sha256');
    expect(p.encoding ?? 'hex').toBe('hex');
  });

  it('pins "Request valid?" to test $json.ok, wired true to Test request? and false to Reject request, with no extra fan-out', () => {
    const n = node(wf, 'Request valid?');
    const conditions = (n.parameters.conditions as { conditions: { leftValue: string; operator: unknown }[] }).conditions;
    expect(conditions).toHaveLength(1);
    expect(conditions[0]?.leftValue).toBe('={{ $json.ok }}');
    expect(conditions[0]?.operator).toEqual({ type: 'boolean', operation: 'true', singleValue: true });

    const connections = wf.connections as Record<string, { main: { node: string; type: string; index: number }[][] }>;
    expect(connections['Request valid?']?.main).toEqual([
      [{ node: 'Test request?', type: 'main', index: 0 }],
      [{ node: 'Reject request', type: 'main', index: 0 }],
    ]);
  });

  it('pins "Test request?" to test $json.test === true, wired true to Respond test (200 { status: test }) and false to Read config, so a test request never reaches the config, the insert or process-lead', () => {
    const n = node(wf, 'Test request?');
    const conditions = (n.parameters.conditions as { conditions: { leftValue: string; operator: unknown }[] }).conditions;
    expect(conditions).toHaveLength(1);
    expect(conditions[0]?.leftValue).toBe('={{ $json.test === true }}');
    expect(conditions[0]?.operator).toEqual({ type: 'boolean', operation: 'true', singleValue: true });

    const connections = wf.connections as Record<string, { main: { node: string; type: string; index: number }[][] }>;
    expect(connections['Test request?']?.main).toEqual([
      [{ node: 'Respond test', type: 'main', index: 0 }],
      [{ node: 'Read config', type: 'main', index: 0 }],
    ]);
    expect(connections['Respond test']).toBeUndefined();

    const respond = node(wf, 'Respond test').parameters as { responseBody: string; options: { responseCode: number } };
    expect(respond.responseBody).toBe("={{ { status: 'test' } }}");
    expect(respond.options.responseCode).toBe(200);
  });

  it('pins "Read config" with alwaysOutputData and executeOnce as defense in depth, on top of the node\'s own loud failure on a missing file', () => {
    const n = node(wf, 'Read config');
    expect(n.alwaysOutputData).toBe(true);
    expect(n.executeOnce).toBe(true);
  });

  it('pins "Record request" with alwaysOutputData, so a replay with no RETURNING row still reaches the gate after it', () => {
    const n = node(wf, 'Record request');
    expect(n.alwaysOutputData).toBe(true);
  });

  it('pins "New request?" to test $json.event_id exists, wired true to Respond accepted and false to Respond duplicate, with no extra fan-out', () => {
    const n = node(wf, 'New request?');
    const conditions = (n.parameters.conditions as { conditions: { leftValue: string; operator: unknown }[] }).conditions;
    expect(conditions).toHaveLength(1);
    expect(conditions[0]?.leftValue).toBe('={{ $json.event_id }}');
    expect(conditions[0]?.operator).toEqual({ type: 'string', operation: 'exists', singleValue: true });

    const connections = wf.connections as Record<string, { main: { node: string; type: string; index: number }[][] }>;
    expect(connections['New request?']?.main).toEqual([
      [{ node: 'Respond accepted', type: 'main', index: 0 }],
      [{ node: 'Respond duplicate', type: 'main', index: 0 }],
    ]);
  });

  it('wires "Respond accepted" to the fire-and-forget hand-off, with "Prepare lead" anchored on .first()', () => {
    const connections = wf.connections as Record<string, { main: { node: string; type: string; index: number }[][] }>;
    expect(connections['Respond accepted']?.main).toEqual([[{ node: 'Prepare lead', type: 'main', index: 0 }]]);
    expect(connections['Prepare lead']?.main).toEqual([[{ node: 'Process lead', type: 'main', index: 0 }]]);

    const assignments = (node(wf, 'Prepare lead').parameters.assignments as { assignments: { name: string; value: string }[] }).assignments;
    expect(assignments.find((a) => a.name === 'lead')?.value).toBe("={{ $('Verify request').first().json.lead }}");
    expect(assignments.find((a) => a.name === 'config')?.value).toBe("={{ $('Parse config').first().json.config }}");
  });

  it('pins "Process lead" to call cvbProcessLead01 by ID, fire-and-forget', () => {
    const n = node(wf, 'Process lead');
    expect(n.typeVersion).toBe(1.4);
    expect(n.parameters.source).toBe('database');
    expect(n.parameters.workflowId).toEqual({ __rl: true, mode: 'id', value: 'cvbProcessLead01' });
    expect(n.parameters.mode).toBe('each');
    expect((n.parameters.options as { waitForSubWorkflow?: boolean }).waitForSubWorkflow).toBe(false);
  });
});

describe('process-lead.json', () => {
  const wf = readWorkflow('workflows/process-lead.json');

  it('pins "When called" to accept all data with no declared schema', () => {
    const n = node(wf, 'When called');
    expect(n.parameters.inputSource).toBe('passthrough');
  });

  it('pins "Row fields" to JSON mode over $json.row', () => {
    const n = node(wf, 'Row fields');
    expect(n.parameters.mode).toBe('raw');
    expect(n.parameters.jsonOutput).toBe('={{ $json.row }}');
  });

  it('wires every node in order, with no extra fan-out', () => {
    const connections = wf.connections as Record<string, { main: { node: string; type: string; index: number }[][] }>;
    expect(connections).toEqual({
      'When called': { main: [[{ node: 'Map lead', type: 'main', index: 0 }]] },
      'Map lead': { main: [[{ node: 'Row fields', type: 'main', index: 0 }]] },
      'Row fields': { main: [[{ node: 'Append lead row', type: 'main', index: 0 }]] },
      'Append lead row': {
        main: [
          [
            { node: 'Email team', type: 'main', index: 0 },
            { node: 'Email customer', type: 'main', index: 0 },
          ],
        ],
      },
    });
  });

  it('pins "Append lead row": appendOrUpdate matched on request_uuid, autoMapInputData, RAW, handlingExtraData error, and the config-driven locators', () => {
    const n = node(wf, 'Append lead row');
    expect(n.parameters.resource).toBe('sheet');
    // A retry after the row landed updates that row instead of adding a second one. The key is the
    // full request_uuid (unique in WordPress), never the reference, an 8-hex prefix of a UUID the
    // visitor's browser chose, which a crafted lead could share with another lead.
    expect(n.parameters.operation).toBe('appendOrUpdate');
    expect((n.parameters.columns as { matchingColumns?: string[] }).matchingColumns).toEqual(['request_uuid']);
    expect(n.parameters.documentId).toEqual({
      __rl: true,
      mode: 'id',
      value: "={{ $('When called').first().json.config.google.leads_sheet_id }}",
    });
    expect(n.parameters.sheetName).toEqual({
      __rl: true,
      mode: 'name',
      value: "={{ $('When called').first().json.config.google.leads_tab }}",
    });
    expect((n.parameters.columns as { mappingMode?: string }).mappingMode).toBe('autoMapInputData');
    expect((n.parameters.options as { cellFormat?: string }).cellFormat).toBe('RAW');
    // n8n's default ('insertInNewColumn', checked against 2.45.7) silently adds a column for a renamed header;
    // 'error' fails the node and alerts.
    expect((n.parameters.options as { handlingExtraData?: string }).handlingExtraData).toBe('error');
    expect(n.retryOnFail).toBe(true);
    expect(n.maxTries).toBe(3);
    expect(n.waitBetweenTries).toBe(1000);
  });

  it('the matching column is one of the sheet\'s headers, and Map lead fills it', () => {
    const n = node(wf, 'Append lead row');
    const [matching] = (n.parameters.columns as { matchingColumns: string[] }).matchingColumns;
    expect(matching).toBe('request_uuid');
    expect(SHEET_HEADERS as readonly string[]).toContain(matching);
    expect(SHEET_HEADERS).toContain('reference');
  });

  it('pins "Email team" as plain text, anchored on "Map lead", with no senderName (send-only credential)', () => {
    const n = node(wf, 'Email team');
    expect(n.parameters.emailType).toBe('text');
    expect(n.parameters.sendTo).toBe("={{ $('Map lead').first().json.team.to }}");
    expect(n.parameters.subject).toBe("={{ $('Map lead').first().json.team.subject }}");
    expect(n.parameters.message).toBe("={{ $('Map lead').first().json.team.text }}");
    const options = n.parameters.options as { appendAttribution?: boolean; senderName?: string };
    expect(options.appendAttribution).toBe(false);
    expect(options.senderName).toBeUndefined();
  });

  it('pins "Email customer" as HTML with a reply-to set to the team address, with no senderName (send-only credential)', () => {
    const n = node(wf, 'Email customer');
    expect(n.parameters.emailType).toBe('html');
    expect(n.parameters.sendTo).toBe("={{ $('Map lead').first().json.customer.to }}");
    expect(n.parameters.subject).toBe("={{ $('Map lead').first().json.customer.subject }}");
    expect(n.parameters.message).toBe("={{ $('Map lead').first().json.customer.html }}");
    const options = n.parameters.options as { appendAttribution?: boolean; replyTo?: string; senderName?: string };
    expect(options.appendAttribution).toBe(false);
    expect(options.replyTo).toBe("={{ $('Map lead').first().json.customer.reply_to }}");
    expect(options.senderName).toBeUndefined();
  });
});

describe('error-handler.json', () => {
  const wf = readWorkflow('workflows/error-handler.json');

  it('carries no settings.errorWorkflow, so a failure here never loops back into itself', () => {
    expect((wf.settings as { errorWorkflow?: string }).errorWorkflow).toBeUndefined();
  });

  it('pins "Read config" with alwaysOutputData and executeOnce, matching lead-intake\'s own defense in depth', () => {
    const n = node(wf, 'Read config');
    expect(n.alwaysOutputData).toBe(true);
    expect(n.executeOnce).toBe(true);
  });

  it('wires On workflow error → Read config → Parse config → Alert input → Compose alert → Email operator, with no extra fan-out', () => {
    const connections = wf.connections as Record<string, { main: { node: string; type: string; index: number }[][] }>;
    expect(connections).toEqual({
      'On workflow error': { main: [[{ node: 'Read config', type: 'main', index: 0 }]] },
      'Read config': { main: [[{ node: 'Parse config', type: 'main', index: 0 }]] },
      'Parse config': { main: [[{ node: 'Alert input', type: 'main', index: 0 }]] },
      'Alert input': { main: [[{ node: 'Compose alert', type: 'main', index: 0 }]] },
      'Compose alert': { main: [[{ node: 'Email operator', type: 'main', index: 0 }]] },
    });
  });

  it('pins "Alert input" to hand Compose alert the config, the trigger\'s own output and the Bogota time', () => {
    const n = node(wf, 'Alert input');
    expect(n.type).toBe('n8n-nodes-base.set');
    expect(n.parameters.mode).toBe('raw');
    expect(n.parameters.jsonOutput).toBe(
      "={{ { config: $json.config, failure: $('On workflow error').first().json, time: $now.setZone('America/Bogota').toFormat('yyyy-LL-dd HH:mm') } }}",
    );
  });

  it('pins "Email operator" as plain text over Compose alert\'s to, subject and text', () => {
    const n = node(wf, 'Email operator');
    expect(n.parameters.emailType).toBe('text');
    expect(n.parameters.sendTo).toBe('={{ $json.to }}');
    expect(n.parameters.subject).toBe('={{ $json.subject }}');
    expect(n.parameters.message).toBe('={{ $json.text }}');
    const options = n.parameters.options as { appendAttribution?: boolean; senderName?: string };
    expect(options.appendAttribution).toBe(false);
    expect(options.senderName).toBeUndefined();
    expect(n.retryOnFail).toBe(true);
    expect(n.maxTries).toBe(3);
    expect(n.waitBetweenTries).toBe(1000);
  });
});

describe('weekly-digest.json', () => {
  const wf = readWorkflow('workflows/weekly-digest.json');

  it('runs every Monday at 08:00 in America/Bogota', () => {
    const trigger = node(wf, 'Every Monday 08:00');
    expect(trigger.type).toBe('n8n-nodes-base.scheduleTrigger');
    expect(trigger.parameters.rule).toEqual({ interval: [{ field: 'cronExpression', expression: '0 8 * * 1' }] });
    expect((wf.settings as { timezone?: string }).timezone).toBe('America/Bogota');
  });

  it('wires Every Monday 08:00 → Read config → Parse config → Read leads → All rows → Digest input → Compose digest → Email digest', () => {
    const chain = ['Every Monday 08:00', 'Read config', 'Parse config', 'Read leads', 'All rows', 'Digest input', 'Compose digest', 'Email digest'];
    const expected = Object.fromEntries(chain.slice(0, -1).map((name, i) => [name, { main: [[{ node: chain[i + 1], type: 'main', index: 0 }]] }]));
    expect(wf.connections).toEqual(expected);
  });

  it('reads the sheet and keeps no execution data on success', () => {
    const settings = wf.settings as { errorWorkflow?: string; saveDataSuccessExecution?: string };
    expect(settings.errorWorkflow).toBe('cvbErrorHandler1');
    expect(settings.saveDataSuccessExecution).toBe('none');
    const read = node(wf, 'Read leads');
    expect(read.parameters.operation).toBe('read');
    expect(read.alwaysOutputData).toBe(true);
    expect(read.retryOnFail).toBe(true);
    expect(read.maxTries).toBe(3);
    expect(read.waitBetweenTries).toBe(1000);
  });

  it('hands Compose digest the config, every row and the Bogota time', () => {
    const n = node(wf, 'Digest input');
    expect(n.parameters.mode).toBe('raw');
    expect(n.parameters.jsonOutput).toBe("={{ { config: $('Parse config').first().json.config, rows: $json.rows ?? [], now: $now.setZone('America/Bogota').toISO() } }}");
    expect(node(wf, 'All rows').parameters).toMatchObject({ aggregate: 'aggregateAllItemData', destinationFieldName: 'rows' });
  });

  it('Email digest is plain text, without attribution, with 3 retries', () => {
    const n = node(wf, 'Email digest');
    expect(n.parameters.emailType).toBe('text');
    expect(n.parameters.sendTo).toBe('={{ $json.to }}');
    expect(n.parameters.subject).toBe('={{ $json.subject }}');
    expect(n.parameters.message).toBe('={{ $json.text }}');
    const options = n.parameters.options as { appendAttribution?: boolean; senderName?: string };
    expect(options.appendAttribution).toBe(false);
    expect(options.senderName).toBeUndefined();
    expect(n.retryOnFail).toBe(true);
    expect(n.maxTries).toBe(3);
    expect(n.waitBetweenTries).toBe(1000);
  });
});
