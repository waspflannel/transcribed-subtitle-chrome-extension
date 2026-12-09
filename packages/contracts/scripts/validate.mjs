import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import SwaggerParser from '@apidevtools/swagger-parser';
import Ajv2020 from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const schemasDir = path.join(root, 'schemas');
const fixturesDir = path.join(root, 'fixtures');
const languageCatalog = JSON.parse(fs.readFileSync(path.join(root, 'languages.json'), 'utf8'));

const schemaFiles = fs
  .readdirSync(schemasDir)
  .filter((file) => file.endsWith('.schema.json'))
  .sort();

const ajv = new Ajv2020({
  allErrors: true,
  strict: true,
  strictRequired: false,
  schemas: [],
});

addFormats(ajv);

const schemas = new Map();

for (const file of schemaFiles) {
  const schemaPath = path.join(schemasDir, file);
  const schema = JSON.parse(fs.readFileSync(schemaPath, 'utf8'));
  schemas.set(file, schema);
  ajv.addSchema(schema, file);
}

validateLanguageCatalog(languageCatalog);
validateLanguageSchemaEnums(languageCatalog, schemas);

for (const [file, schema] of schemas) {
  ajv.compile(schema);
  console.log(`compiled ${file}`);
}

const fixtures = [
  ['create-subtitle-job-request.schema.json', 'valid-create-subtitle-job-request.json'],
  ['learning-token-request.schema.json', 'valid-learning-token-request.json'],
  ['learning-token-response.schema.json', 'valid-learning-token-response.json'],
  ['lyrics-correction-request.schema.json', 'valid-lyrics-correction-request.json'],
  ['lyrics-correction-status.schema.json', 'valid-lyrics-correction-status.json'],
  ['lyrics-correction-cancel-request.schema.json', 'valid-lyrics-correction-cancel-request.json'],
  ['quick-fix-token-request.schema.json', 'valid-quick-fix-token-request.json'],
  ['job-response.schema.json', 'valid-job-response.json'],
  ['subtitle-job-history-response.schema.json', 'valid-subtitle-job-history-response.json'],
  ['track-response.schema.json', 'valid-track-response.json'],
  ['partial-track-response.schema.json', 'valid-partial-track-response.json'],
  ['api-error.schema.json', 'valid-api-error.json'],
];

for (const [schemaFile, fixtureFile] of fixtures) {
  const validate = ajv.getSchema(schemaFile);
  const fixture = JSON.parse(fs.readFileSync(path.join(fixturesDir, fixtureFile), 'utf8'));

  if (!validate(fixture)) {
    throw new Error(`${fixtureFile} failed ${schemaFile}: ${ajv.errorsText(validate.errors)}`);
  }

  console.log(`validated ${fixtureFile}`);
}

const lyricsCorrectionStatus = ajv.getSchema('lyrics-correction-status.schema.json');

const generationRequest = ajv.getSchema('create-subtitle-job-request.schema.json');
const generationFixture = JSON.parse(fs.readFileSync(path.join(fixturesDir, 'valid-create-subtitle-job-request.json'), 'utf8'));
for (const aiProvider of ['openai', 'cerebras', 'gemini', 'openrouter', 'groq', 'deepseek', 'mistral', 'xai', 'openai_compatible']) {
  if (!generationRequest({ ...generationFixture, aiProvider })) throw new Error('Valid AI provider rejected.');
}
for (const aiModel of ['opus', 'sonnet', 'haiku']) {
  if (!generationRequest({ ...generationFixture, aiProvider: 'claude', aiModel })) throw new Error(`Valid Claude model ${aiModel} rejected.`);
}
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'claude' }, 'Claude request without a model');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'claude', aiModel: 'claude-opus-4' }, 'Claude request with an unknown model');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'claude', aiModel: 'sonnet', aiFastMode: true }, 'Claude request with fast mode');
for (const aiModel of ['claude-fable-5-1', 'claude-opus-5', 'claude-opus-4-8', 'claude-sonnet-5']) {
  if (!generationRequest({ ...generationFixture, aiProvider: 'claude', aiModel })) throw new Error(`Valid Claude model ${aiModel} rejected.`);
}
for (const aiModel of ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-fable-5-1', 'claude-sonnet-4-6']) {
  if (!generationRequest({ ...generationFixture, aiProvider: 'anthropic', aiModel })) throw new Error(`Valid Claude API model ${aiModel} rejected.`);
}
if (!generationRequest({ ...generationFixture, aiProvider: 'anthropic' })) throw new Error('Claude API request using saved settings slug rejected.');
for (const aiModel of ['claude-opus-5-5', 'claude-opus-5', 'claude-opus-4-8']) {
  if (!generationRequest({ ...generationFixture, aiProvider: 'anthropic', aiModel, aiFastMode: true })) throw new Error(`Claude API fast mode on ${aiModel} rejected.`);
}
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'anthropic', aiModel: '../etc' }, 'Claude API request with unsafe slug');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'anthropic', aiModel: 'sonnet' }, 'Claude API request with a subscription alias');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'anthropic', aiModel: 'claude-sonnet-5-5', aiFastMode: true }, 'Claude API fast mode on a model without it');
for (const aiProvider of ['auto', 'hybrid', 'invalid', null, 1]) {
  if (generationRequest({ ...generationFixture, aiProvider })) throw new Error('Invalid AI provider accepted.');
}
if (!generationRequest({ ...generationFixture, aiProvider: 'codex', aiModel: 'test-model', aiFastMode: true })) throw new Error('Valid Codex request rejected.');
if (!generationRequest({ ...generationFixture, aiProvider: 'openai', initialAiProvider: 'local_fast_translator', refinementEnabled: true })) throw new Error('Valid two-stage local initial analysis request rejected.');
if (!generationRequest({ ...generationFixture, aiProvider: 'openai', initialAiProvider: 'cerebras', refinementEnabled: false })) throw new Error('Valid two-stage cloud initial analysis without refinement rejected.');
assertInvalid(generationRequest, { ...generationFixture, initialAiProvider: 'invalid' }, 'invalid initialAiProvider');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'codex' }, 'Codex request without a model');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'openai', aiModel: 'test-model' }, 'API request with a Codex model');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'cerebras', aiFastMode: true }, 'API request with Codex fast mode');
assertInvalid(generationRequest, { ...generationFixture, aiProvider: 'codex', aiModel: '../config' }, 'unsafe model id');
const codexAccount = ajv.getSchema('codex-account.schema.json');
const account = { available: true, connected: false, models: [], login: { status: 'awaiting_authorization', authUrl: 'https://auth.openai.com/oauth/authorize?client_id=test' } };
if (!codexAccount(account)) throw new Error('Valid Codex account rejected.');
assertInvalid(codexAccount, { ...account, accessToken: 'secret' }, 'Codex credential leak');
for (const authUrl of ['https://auth.openai.com/oauth/authorize?client_id=test', 'https://chatgpt.com/auth/login']) {
  if (!codexAccount({ ...account, login: { ...account.login, authUrl } })) throw new Error('Valid OAuth URL rejected.');
}
for (const authUrl of ['https://example.com/sign-in', 'https://auth.openai.com:443/', 'https://user@auth.openai.com/', 'https://chatgpt.com\\@evil.com/', 'https://chatgpt.com/\n', 'https://chatgpt.com/'+ 'a'.repeat(4096)]) {
  assertInvalid(codexAccount, { ...account, login: { ...account.login, authUrl } }, 'untrusted OAuth URL');
}
const claudeAccount = ajv.getSchema('claude-account.schema.json');
const claude = { available: true, connected: false, email: null, login: { status: 'awaiting_code', authUrl: 'https://claude.com/cai/oauth/authorize?code=true' } };
if (!claudeAccount(claude)) throw new Error('Valid Claude account rejected.');
if (!claudeAccount({ ...claude, connected: true, email: 'me@example.com', login: null })) throw new Error('Connected Claude account rejected.');
assertInvalid(claudeAccount, { ...claude, accessToken: 'secret' }, 'Claude credential leak');
for (const authUrl of ['https://example.com/sign-in', 'https://claude.com:443/', 'https://claude.com\\@evil.com/', 'https://claude.ai/\n']) {
  assertInvalid(claudeAccount, { ...claude, login: { ...claude.login, authUrl } }, 'untrusted Claude OAuth URL');
}
assertInvalid(codexAccount, { ...account, login: { status: 'awaiting_authorization', verificationUrl: 'https://auth.openai.com/codex/device', userCode: 'ABCD-EFGH' } }, 'retired device login response');
const unavailableTranslation = JSON.parse(fs.readFileSync(path.join(fixturesDir, 'valid-track-response.json'), 'utf8'));
unavailableTranslation.cues[0].translatedText = '';
if (!ajv.getSchema('track-response.schema.json')(unavailableTranslation)) throw new Error('Unavailable translation was rejected.');

const invalidLyricsCorrectionFixtures = [
  'invalid-lyrics-correction-queued-aligning.json',
  'invalid-lyrics-correction-running-queued.json',
  'invalid-lyrics-correction-completed-failed.json',
  'invalid-lyrics-correction-failed-completed.json',
  'invalid-lyrics-correction-cancelled-aligning.json',
];

for (const fixtureFile of invalidLyricsCorrectionFixtures) {
  const fixture = JSON.parse(fs.readFileSync(path.join(fixturesDir, fixtureFile), 'utf8'));

  if (lyricsCorrectionStatus(fixture)) {
    throw new Error(`${fixtureFile} unexpectedly passed lyrics correction status validation.`);
  }

  console.log(`rejected ${fixtureFile}`);
}

const quickFixTokenRequest = ajv.getSchema('quick-fix-token-request.schema.json');
assertInvalid(
  quickFixTokenRequest,
  JSON.parse(fs.readFileSync(path.join(fixturesDir, 'invalid-quick-fix-token-request-whitespace.json'), 'utf8')),
  'whitespace-only quick fix text',
);

const lyricsCorrectionRequest = ajv.getSchema('lyrics-correction-request.schema.json');
const correctionPayload = { expectedTrackId: '018f9e2f-0d8c-7500-8f38-9f4c5d1b3041', lyrics: 'First line' };
for (const selection of [{}, { aiProvider: 'openai' }, { aiProvider: 'cerebras' }, { aiProvider: 'gemini' }, { aiProvider: 'openrouter' }, { aiProvider: 'groq' }, { aiProvider: 'deepseek' }, { aiProvider: 'mistral' }, { aiProvider: 'xai' }, { aiProvider: 'openai_compatible' }, { aiProvider: 'claude', aiModel: 'haiku' }, { aiProvider: 'anthropic' }, { aiProvider: 'anthropic', aiModel: 'claude-sonnet-4-6' }, { aiProvider: 'anthropic', aiModel: 'claude-opus-5-5', aiFastMode: true }, { aiProvider: 'codex', aiModel: 'gpt-codex', aiFastMode: true }]) {
  if (!lyricsCorrectionRequest({ ...correctionPayload, ...selection })) throw new Error(`Rejected valid correction selection: ${JSON.stringify(selection)}`);
}
for (const selection of [{ aiProvider: 'codex' }, { aiProvider: 'codex', aiModel: '../model' }, { aiProvider: 'codex', aiModel: 'gpt-codex', aiFastMode: 'true' }, { aiProvider: 'openai', aiModel: 'gpt-codex' }, { aiProvider: 'cerebras', aiFastMode: true }, { aiProvider: 'claude' }, { aiProvider: 'claude', aiModel: 'gpt-codex' }, { aiProvider: 'anthropic', aiModel: 'sonnet' }, { aiProvider: 'anthropic', aiModel: 'claude-haiku-5-5', aiFastMode: true }, { aiModel: 'gpt-codex' }]) {
  assertInvalid(lyricsCorrectionRequest, { ...correctionPayload, ...selection }, `invalid correction selection ${JSON.stringify(selection)}`);
}
const correctionWithAi = { attemptId: correctionPayload.expectedTrackId, status: 'queued', stage: 'queued', updatedAt: '2026-10-07T12:00:00Z', aiProvider: 'codex', aiModel: 'gpt-codex', aiFastMode: true };
if (!lyricsCorrectionStatus(correctionWithAi)) throw new Error('Rejected correction status with pinned AI selection');
if (!lyricsCorrectionStatus({ ...correctionWithAi, aiProvider: 'claude', aiModel: 'sonnet', aiFastMode: false })) throw new Error('Rejected Claude correction status');
assertInvalid(lyricsCorrectionStatus, { ...correctionWithAi, aiProvider: 'unknown' }, 'unknown correction provider');
assertInvalid(lyricsCorrectionStatus, { ...correctionWithAi, aiModel: undefined }, 'partial correction AI selection');
assertInvalid(lyricsCorrectionStatus, { ...correctionWithAi, aiProvider: 'openai' }, 'API correction with fast mode');
for (const allowPartial of [true, false, 'true', null]) {
  assertInvalid(lyricsCorrectionRequest, { ...correctionPayload, allowPartial }, 'removed allowPartial field');
}

const instanceSettings = ajv.getSchema('instance-settings.schema.json');
const updateSettings = ajv.getSchema('update-instance-settings.schema.json');
const settings = { providers: { openai: { configured: true, model: 'm' }, cerebras: { configured: false, model: 'm' }, gemini: { configured: false, model: 'm' }, openrouter: { configured: true, model: 'openai/gpt-4.1-mini' }, groq: { configured: false, model: 'm' }, deepseek: { configured: false, model: 'm' }, mistral: { configured: false, model: 'm' }, xai: { configured: false, model: 'm' }, openai_compatible: { configured: false, model: '', baseUrl: null, label: 'Custom' }, whisper_compatible: { configured: false, model: 'whisper-1', baseUrl: 'https://api.openai.com/v1', label: 'OpenAI Whisper' }, elevenlabs: { configured: true, model: 'm' }, claude: { configured: true, available: true }, anthropic: { configured: false, model: 'claude-sonnet-5-5' } }, transcriptionProvider: 'elevenlabs', retentionDays: null };
if (!instanceSettings(settings)) throw new Error('Rejected valid instance settings');
if (!instanceSettings({
  ...settings,
  cohereLocal: { available: true, configured: true, loaded: false, model: 'cohere-transcribe-2.0-nano', languages: ['eng'] },
  localFastTranslator: { enabled: true, available: true, configured: true, loaded: true, gpuLayers: 32, cpuLayers: 4, model: 'qwen-4b', url: 'http://127.0.0.1:8788' },
})) throw new Error('Rejected valid instance settings with local model residency fields');
assertInvalid(instanceSettings, {
  ...settings,
  localFastTranslator: { enabled: true, available: true, configured: true, loaded: true, gpuLayers: 32, cpuLayers: -1, model: 'qwen-4b', url: 'http://127.0.0.1:8788' },
}, 'negative localFastTranslator cpuLayers');
assertInvalid(instanceSettings, { ...settings, providers: { ...settings.providers, claude: { ...settings.providers.claude, apiKey: 'secret' } } }, 'Claude token leak');
if (!updateSettings({ providers: { claude: { apiKey: 'tok' } } })) throw new Error('Rejected Claude token update');
if (!updateSettings({ providers: { openrouter: { apiKey: 'or-key', model: 'anthropic/claude-sonnet-4' }, anthropic: { model: 'claude-sonnet-4-6' }, openai: { model: null }, openai_compatible: { label: 'Ollama', baseUrl: 'http://127.0.0.1:11434/v1', model: 'qwen2.5:7b', apiKey: null }, whisper_compatible: { label: 'Groq Whisper', baseUrl: 'https://api.groq.com/openai/v1', model: 'whisper-large-v3', apiKey: 'gsk-1' } }, transcriptionProvider: 'whisper_compatible' })) throw new Error('Rejected custom endpoint update');
for (const unsafeModel of ['../etc', 'a..b', 'bad model', '']) {
  assertInvalid(updateSettings, { providers: { openrouter: { model: unsafeModel } } }, `unsafe model ${JSON.stringify(unsafeModel)}`);
}
for (const forbiddenModel of ['elevenlabs', 'claude']) {
  assertInvalid(updateSettings, { providers: { [forbiddenModel]: { model: 'custom' } } }, `model override on ${forbiddenModel}`);
}
for (const removed of [{ thinking: 'medium' }, { model: 'sonnet' }]) {
  assertInvalid(instanceSettings, { ...settings, providers: { ...settings.providers, claude: { ...settings.providers.claude, ...removed } } }, `Claude settings with removed ${JSON.stringify(removed)}`);
}
for (const claude of [{ model: 'sonnet' }, { thinking: 'medium' }, { fastMode: true }]) {
  assertInvalid(updateSettings, { providers: { claude } }, `Claude update ${JSON.stringify(claude)}`);
}

const correctionStatuses = ['queued', 'running', 'completed', 'failed', 'cancelled'];
const correctionStages = ['queued', 'aligning', 'rebuilding', 'romanizing', 'finalizing', 'completed', 'failed', 'cancelled'];
const validCorrectionStageByStatus = {
  queued: ['queued'],
  running: ['aligning', 'rebuilding', 'romanizing', 'finalizing'],
  completed: ['completed'],
  failed: ['failed'],
  cancelled: ['cancelled'],
};

for (const status of correctionStatuses) {
  for (const stage of correctionStages) {
    if (validCorrectionStageByStatus[status].includes(stage)) continue;

    assertInvalid(lyricsCorrectionStatus, {
      attemptId: '018f9e2f-0d8c-7500-8f38-9f4c5d1b3040',
      status,
      stage,
      updatedAt: '2026-08-13T00:00:00Z',
      ...(status === 'failed' ? { errorCode: 'lyrics_correction_failed', message: 'failed' } : {}),
    }, `invalid correction status/stage pair ${status}/${stage}`);
  }
}

const createSubtitleJobRequest = ajv.getSchema('create-subtitle-job-request.schema.json');
assertInvalid(createSubtitleJobRequest, {
  youtubeVideoId: 'dQw4w9WgXcQ',
  sourceLanguage: 'not-a-language',
  targetLanguage: 'eng',
}, 'invalid source language');
assertInvalid(createSubtitleJobRequest, {
  youtubeVideoId: 'dQw4w9WgXcQ',
  sourceLanguage: 'eng',
  targetLanguage: 'auto',
}, 'target language auto');
assertInvalid(createSubtitleJobRequest, {
  youtubeVideoId: 'dQw4w9WgXcQ',
  sourceLanguage: 'eng',
  targetLanguage: 'not-a-language',
}, 'invalid target language');

assertInvalid(lyricsCorrectionStatus, {
  attemptId: '018f9e2f-0d8c-7500-8f38-9f4c5d1b3010',
  status: 'queued',
  stage: 'queued',
  updatedAt: '2026-08-13T00:00:00Z',
  track: {},
}, 'queued correction with track');
assertInvalid(lyricsCorrectionStatus, {
  attemptId: '018f9e2f-0d8c-7500-8f38-9f4c5d1b3010',
  status: 'completed',
  stage: 'completed',
  updatedAt: '2026-08-13T00:00:00Z',
  errorCode: 'lyrics_correction_failed',
  message: 'failed',
}, 'completed correction with error');
assertInvalid(lyricsCorrectionStatus, {
  attemptId: '018f9e2f-0d8c-7500-8f38-9f4c5d1b3010',
  status: 'cancelled',
  stage: 'cancelled',
  updatedAt: '2026-08-13T00:00:00Z',
  message: 'cancelled',
}, 'cancelled correction with error');

await SwaggerParser.validate(path.join(root, 'openapi.json'));
console.log('validated openapi.json');

function validateLanguageCatalog(catalog) {
  const languages = catalog.languages;

  if (!Array.isArray(languages) || languages.length !== 94) {
    throw new Error('languages.json must define Auto detect plus the 93 WER-ranked language choices.');
  }

  const codes = new Set();
  const tierCounts = new Map([
    ['excellent', 0],
    ['high', 0],
    ['good', 0],
    ['moderate', 0],
  ]);

  for (const language of languages) {
    if (
      typeof language?.code !== 'string' ||
      typeof language?.label !== 'string' ||
      !['auto', 'excellent', 'high', 'good', 'moderate'].includes(language?.tier)
    ) {
      throw new Error('languages.json contains an invalid language entry.');
    }

    if (codes.has(language.code)) {
      throw new Error(`languages.json contains duplicate language code ${language.code}.`);
    }

    codes.add(language.code);

    if (language.code === 'auto') {
      if (language.tier !== 'auto' || language.sourceOnly !== true) {
        throw new Error('languages.json auto detection must be source-only with tier auto.');
      }

      continue;
    }

    if (language.sourceOnly === true) {
      throw new Error(`languages.json only auto can be source-only, found ${language.code}.`);
    }

    tierCounts.set(language.tier, (tierCounts.get(language.tier) ?? 0) + 1);
  }

  const expectedTierCounts = new Map([
    ['excellent', 36],
    ['high', 21],
    ['good', 18],
    ['moderate', 18],
  ]);

  for (const [tier, expectedCount] of expectedTierCounts) {
    if (tierCounts.get(tier) !== expectedCount) {
      throw new Error(`languages.json ${tier} tier must contain ${expectedCount} languages.`);
    }
  }

  if (!codes.has('auto')) {
    throw new Error('languages.json must include source-only auto detection.');
  }
}

function validateLanguageSchemaEnums(catalog, schemas) {
  const sourceLanguageCodes = catalog.languages.map((language) => language.code);
  const targetLanguageCodes = catalog.languages
    .filter((language) => language.sourceOnly !== true)
    .map((language) => language.code);

  assertEnum(
    schemas.get('create-subtitle-job-request.schema.json').properties.sourceLanguage.enum,
    sourceLanguageCodes,
    'create request sourceLanguage',
  );
  assertEnum(
    schemas.get('create-subtitle-job-request.schema.json').properties.targetLanguage.enum,
    targetLanguageCodes,
    'create request targetLanguage',
  );
  assertEnum(schemas.get('job-response.schema.json').properties.sourceLanguage.enum, sourceLanguageCodes, 'job sourceLanguage');
  assertEnum(schemas.get('job-response.schema.json').properties.targetLanguage.enum, targetLanguageCodes, 'job targetLanguage');
  assertEnum(
    schemas.get('job-response.schema.json').properties.detectedSourceLanguage.enum,
    targetLanguageCodes,
    'job detectedSourceLanguage',
  );
  assertEnum(schemas.get('track-response.schema.json').properties.sourceLanguage.enum, sourceLanguageCodes, 'track sourceLanguage');
  assertEnum(schemas.get('track-response.schema.json').properties.targetLanguage.enum, targetLanguageCodes, 'track targetLanguage');
  assertEnum(
    schemas.get('track-response.schema.json').properties.detectedSourceLanguage.enum,
    targetLanguageCodes,
    'track detectedSourceLanguage',
  );

  const historyItem = schemas.get('subtitle-job-history-response.schema.json').$defs.SubtitleJobHistoryItem;

  assertEnum(historyItem.properties.sourceLanguage.enum, sourceLanguageCodes, 'history sourceLanguage');
  assertEnum(historyItem.properties.targetLanguage.enum, targetLanguageCodes, 'history targetLanguage');
  assertEnum(historyItem.properties.detectedSourceLanguage.enum, targetLanguageCodes, 'history detectedSourceLanguage');
}

function assertEnum(actual, expected, label) {
  if (JSON.stringify(actual) !== JSON.stringify(expected)) {
    throw new Error(`${label} enum is not synced with languages.json. Run npm run sync:languages.`);
  }
}

function assertInvalid(validate, value, label) {
  if (validate(value)) {
    throw new Error(`Expected ${label} fixture to fail validation.`);
  }

  console.log(`rejected ${label}`);
}
