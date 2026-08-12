import axe from 'axe-core';
import { chromium, type Browser, type BrowserContext } from 'playwright';
import type { ScanFailure, ScanRequest, ScanResponse } from '../types';
import { normalizeViolations } from './normalize';
import { parseSitemapUrls } from './sitemap';
import { normalizeUrl, parseScanUrl, sanitizeErrorMessage } from './url';

const RENDER_DELAY_MS = 1000;
const NAVIGATION_TIMEOUT_MS = 30000;
const REQUEST_DELAY_MS = Number(process.env.SCANNER_REQUEST_DELAY_MS ?? 750);
const BROWSER_USER_AGENT =
  process.env.SCANNER_USER_AGENT?.trim() ||
  'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

async function waitBetweenRequests(): Promise<void> {
  if (!Number.isFinite(REQUEST_DELAY_MS) || REQUEST_DELAY_MS <= 0) {
    return;
  }

  await new Promise((resolve) => setTimeout(resolve, REQUEST_DELAY_MS));
}

async function createBrowserContext(): Promise<{ browser: Browser; context: BrowserContext }> {
  const browser = await chromium.launch();
  const context = await browser.newContext({
    userAgent: BROWSER_USER_AGENT,
    extraHTTPHeaders: {
      Accept: 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
      'Accept-Language': 'en-US,en;q=0.9',
      'Upgrade-Insecure-Requests': '1'
    }
  });

  return { browser, context };
}

async function fetchSitemapXmlWithContext(context: BrowserContext, sitemapUrl: string): Promise<string> {
  const page = await context.newPage();
  page.setDefaultNavigationTimeout(NAVIGATION_TIMEOUT_MS);

  try {
    const response = await page.goto(sitemapUrl, { waitUntil: 'domcontentloaded' });

    if (!response) {
      throw new Error('Failed to fetch sitemap: no response received');
    }

    if (!response.ok()) {
      throw new Error(`Failed to fetch sitemap: HTTP ${response.status()}`);
    }

    const responseText = await response.text().catch(async () => {
      await page.waitForTimeout(500);

      return await page.content();
    });

    if (response.headers()['sg-captcha'] || responseText.includes('/.well-known/sgcaptcha/') || responseText.includes('Checking the site connection security')) {
      throw new Error('Sitemap request was challenged by SiteGround SG-Captcha');
    }

    return responseText;
  } finally {
    await page.close();
  }
}

export async function parseScanUrls(payload: ScanRequest, context?: BrowserContext): Promise<URL[]> {
  if (payload.mode === 'sitemap' || payload.sitemapUrl) {
    if (context) {
      return await parseSitemapUrls(payload.sitemapUrl, (sitemapUrl) => fetchSitemapXmlWithContext(context, sitemapUrl));
    }

    return await parseSitemapUrls(payload.sitemapUrl);
  }

  if (Array.isArray(payload.urls)) {
    if (payload.urls.length === 0) {
      throw new Error('At least one URL is required');
    }

    return payload.urls.map((url) => parseScanUrl(url));
  }

  return [parseScanUrl(payload.url)];
}

export async function scanSingleUrl(url: URL): Promise<ScanResponse> {
  let browser: Browser | undefined;
  let context: BrowserContext | undefined;

  try {
    const browserContext = await createBrowserContext();
    browser = browserContext.browser;
    context = browserContext.context;

    return await scanSingleUrlWithContext(context, url);
  } finally {
    if (context) {
      await context.close();
    }

    if (browser) {
      await browser.close();
    }
  }
}

async function scanSingleUrlWithContext(context: BrowserContext, url: URL): Promise<ScanResponse> {
  const normalizedUrl = normalizeUrl(url);
  const page = await context.newPage();
  page.setDefaultNavigationTimeout(NAVIGATION_TIMEOUT_MS);

  try {
    const response = await page.goto(normalizedUrl, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(RENDER_DELAY_MS);
    await page.addScriptTag({ content: axe.source });

    const results = await page.evaluate(async () => {
      return await (window as typeof window & { axe: typeof axe }).axe.run();
    });

    return {
      url: url.toString(),
      normalizedUrl,
      httpStatus: response?.status() ?? null,
      violations: normalizeViolations(results)
    };
  } finally {
    await page.close();
  }
}

async function scanUrlsWithContext(context: BrowserContext, urls: URL[]): Promise<{ results: ScanResponse[]; failures: ScanFailure[] }> {
  const results: ScanResponse[] = [];
  const failures: ScanFailure[] = [];

  for (const [index, parsedUrl] of urls.entries()) {
    try {
      const result = await scanSingleUrlWithContext(context, parsedUrl);
      results.push(result);
    } catch (error: unknown) {
      const message = error instanceof Error ? sanitizeErrorMessage(error.message) : 'Unknown scan error';
      failures.push({
        url: parsedUrl.toString(),
        error: message
      });
    }

    if (index < urls.length - 1) {
      await waitBetweenRequests();
    }
  }

  return { results, failures };
}

export async function scanUrls(urls: URL[]): Promise<{ results: ScanResponse[]; failures: ScanFailure[] }> {
  let browser: Browser | undefined;
  let context: BrowserContext | undefined;

  try {
    const browserContext = await createBrowserContext();
    browser = browserContext.browser;
    context = browserContext.context;

    return await scanUrlsWithContext(context, urls);
  } finally {
    if (context) {
      await context.close();
    }

    if (browser) {
      await browser.close();
    }
  }
}

export async function scanRequest(
  payload: ScanRequest,
  onUrlsResolved?: (urls: URL[]) => void
): Promise<{ urls: URL[]; results: ScanResponse[]; failures: ScanFailure[] }> {
  let browser: Browser | undefined;
  let context: BrowserContext | undefined;

  try {
    const browserContext = await createBrowserContext();
    browser = browserContext.browser;
    context = browserContext.context;

    const urls = await parseScanUrls(payload, context);
    onUrlsResolved?.(urls);

    const { results, failures } = await scanUrlsWithContext(context, urls);

    return { urls, results, failures };
  } finally {
    if (context) {
      await context.close();
    }

    if (browser) {
      await browser.close();
    }
  }
}
