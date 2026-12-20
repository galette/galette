/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

import crypto from 'node:crypto';
import http from 'node:http';
import { type AddressInfo } from 'node:net';
import { type APIRequestContext, expect, type Page } from '@playwright/test';

export type Credentials = { id: string; secret: string };
export type Tokens = { access_token: string; refresh_token: string; id_token: string; scope: string };

/**
 * A site members sign in on with their Galette account
 *
 * A real server rather than a Playwright route: routes are not called for
 * redirections, and that is how members come back. What it does is written
 * here, not taken from Galette, so that it behaves as any other site would.
 */
export class RelyingParty {
  private server?: http.Server;
  private origin = '';
  credentials: Credentials = { id: '', secret: '' };

  /**
   * @param galette Address of the Galette instance
   */
  constructor(private readonly galette: string) {
  }

  async start(): Promise<void> {
    const server = http.createServer((_request, response) => {
      response.setHeader('Content-Type', 'text/html; charset=utf-8');
      response.end('<!DOCTYPE html><html lang="en"><title>Site</title><h1>Site</h1></html>');
    });
    await new Promise<void>((resolve, reject) => {
      server.once('error', reject);
      server.listen(0, '127.0.0.1', resolve);
    });
    this.server = server;
    this.origin = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
  }

  async stop(): Promise<void> {
    this.server?.closeAllConnections();
    await new Promise(resolve => this.server ? this.server.close(resolve) : resolve(undefined));
  }

  get callback(): string {
    return `${this.origin}/callback`;
  }

  get loggedOut(): string {
    return `${this.origin}/bye`;
  }

  /**
   * Address members are sent to when they sign in
   */
  authorizationUrl(params: Record<string, string> = {}): string {
    return `${this.galette}/oauth/authorize?` + new URLSearchParams({
      response_type: 'code',
      client_id: this.credentials.id,
      redirect_uri: this.callback,
      scope: 'openid profile email',
      state: 'some-state',
      nonce: 'some-nonce',
      ...params,
    });
  }

  /**
   * Address members are sent to when they log out
   */
  logoutUrl(params: Record<string, string>): string {
    return `${this.galette}/oauth/logout?` + new URLSearchParams({
      post_logout_redirect_uri: this.loggedOut,
      ...params,
    });
  }

  /**
   * Wait for the member to come back, and get what Galette sent along
   */
  async answer(page: Page): Promise<URLSearchParams> {
    await page.waitForURL(url => url.href.startsWith(this.callback));
    const params = new URL(page.url()).searchParams;
    expect(params.get('state')).toBe('some-state');
    return params;
  }

  /**
   * Wait for the member to come back, and exchange the code they bring
   */
  async exchange(page: Page, request: APIRequestContext): Promise<Tokens> {
    const code = (await this.answer(page)).get('code');
    expect(code).toBeTruthy();
    const response = await request.post(`${this.galette}/oauth/token`, {
      form: {
        grant_type: 'authorization_code',
        code: code ?? '',
        redirect_uri: this.callback,
        client_id: this.credentials.id,
        client_secret: this.credentials.secret,
      },
    });
    expect(response.status(), await response.text()).toBe(200);
    return await response.json();
  }

  /**
   * Check an identity token as sites do, from what Galette publishes, and read it
   */
  async readIdToken(token: string, request: APIRequestContext): Promise<Record<string, unknown>> {
    const configuration = await (await request.get(`${this.galette}/.well-known/openid-configuration`)).json();
    const { keys } = await (await request.get(configuration.jwks_uri)).json();

    const [header, payload, signature] = token.split('.');
    const decode = (part: string) => JSON.parse(Buffer.from(part, 'base64url').toString());
    const { alg, kid } = decode(header);
    expect(alg).toBe('RS256');
    const key = keys.find((candidate: { kid: string }) => candidate.kid === kid);
    expect(key, `key ${kid} is published`).toBeTruthy();
    expect(
      crypto.verify(
        'RSA-SHA256',
        Buffer.from(`${header}.${payload}`),
        crypto.createPublicKey({ key, format: 'jwk' }),
        Buffer.from(signature, 'base64url')
      ),
      'signature of the identity token'
    ).toBe(true);

    const claims = decode(payload);
    expect(claims.iss).toBe(configuration.issuer);
    expect(claims.aud).toBe(this.credentials.id);
    expect(claims.exp).toBeGreaterThan(Date.now() / 1000);
    return claims;
  }
}
