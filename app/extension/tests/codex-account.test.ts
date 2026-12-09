import { afterEach, expect, it, vi } from 'vitest';
import { guardCodexAccount } from '../utils/api-response-guards';
import { SubtitleApiClient } from '../utils/api';
import type { CodexAccount } from '../utils/contracts';

const disconnected: CodexAccount = { available: true, connected: false, models: [], login: null };
const pending: CodexAccount = { ...disconnected, login: { status: 'awaiting_authorization', authUrl: 'https://auth.openai.com/oauth/authorize?client_id=test&state=test' } };
const connected: CodexAccount = { ...disconnected, connected: true, models: [{ id: 'test-model', name: 'Test', supportsFastMode: true }] };

afterEach(() => {
  vi.clearAllTimers();
  vi.useRealTimers();
});

it.each([
  ['getCodexAccount', 20000], ['disconnectCodex', 20000], ['loginCodex', 35000],
] as const)('allows bounded backend CLI checks before %s completes', async (method, delay) => {
  vi.useFakeTimers();
  const fetcher = vi.fn((_url: string | URL | Request, init?: RequestInit) => new Promise<Response>((resolve, reject) => {
    const timer = setTimeout(() => resolve(new Response(JSON.stringify(disconnected))), delay);
    init?.signal?.addEventListener('abort', () => { clearTimeout(timer); reject(new DOMException('Aborted', 'AbortError')); });
  }));
  const api = new SubtitleApiClient('http://localhost/v1', fetcher as typeof fetch);
  const response = api[method]('install_test');
  const result = expect(response).resolves.toEqual(disconnected);
  await vi.advanceTimersByTimeAsync(delay);
  await result;
});

it('uses separate account endpoints and rejects secrets or unsafe sign-in links', async () => {
  const fetcher = vi.fn(async (_url: string | URL | Request, _init?: RequestInit) => new Response(JSON.stringify(disconnected)));
  const api = new SubtitleApiClient('http://localhost:8001/v1', fetcher as typeof fetch);
  await api.getCodexAccount('install_test');
  await api.loginCodex('install_test');
  await api.disconnectCodex('install_test');
  expect(fetcher.mock.calls.map(call => [call[0], (call[1] as RequestInit).method])).toEqual([
    ['http://localhost:8001/v1/codex', 'GET'], ['http://localhost:8001/v1/codex/login', 'POST'], ['http://localhost:8001/v1/codex', 'DELETE'],
  ]);
  expect(guardCodexAccount(connected)).toEqual(connected);
  expect(guardCodexAccount({ ...pending, login: { ...pending.login, authUrl: 'https://chatgpt.com/auth/login' } }).login?.authUrl).toBe('https://chatgpt.com/auth/login');
  expect(guardCodexAccount({ ...pending, login: { status: 'awaiting_authorization', verificationUrl: 'https://auth.openai.com/codex/device', userCode: 'ABCD-EFGH' } }).login).toEqual({ status: 'failed' });
  for (const value of [{ ...connected, accessToken: 'secret' }, { ...pending, login: { ...pending.login, refreshToken: 'secret' } },
    ...['javascript:alert(1)', 'https://auth.openai.com.example.com/', 'https://user:pass@auth.openai.com/oauth/authorize', 'https://auth.openai.com:443/', 'https://chatgpt.com:8443/', 'https://chatgpt.com\\@example.com/', 'https://chatgpt.com/\n', 'https://chatgpt.com/' + 'a'.repeat(4096)].map(authUrl => ({ ...pending, login: { ...pending.login, authUrl } }))]) {
    expect(() => guardCodexAccount(value)).toThrow();
  }
});
