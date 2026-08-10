import fs from 'fs';
import path from 'path';
import type { ScanFailure, ScanJob, ScanJobStatus, ScanRequest, ScanResponse } from '../types';

interface PersistedJobStore {
  nextJobNumber: number;
  jobs: ScanJob[];
}

const DEFAULT_STORE_PATH = path.resolve(process.cwd(), 'data', 'scan-jobs.json');

function getStorePath(): string {
  const configuredPath = process.env.SCANNER_JOB_STORE_PATH?.trim();

  return configuredPath ? path.resolve(configuredPath) : DEFAULT_STORE_PATH;
}

function isScanJobStatus(value: unknown): value is ScanJobStatus {
  return value === 'queued' || value === 'running' || value === 'completed' || value === 'failed';
}

function isStringArray(value: unknown): value is string[] {
  return Array.isArray(value) && value.every((item) => typeof item === 'string');
}

function isScanResponseArray(value: unknown): value is ScanResponse[] {
  return Array.isArray(value);
}

function isScanFailureArray(value: unknown): value is ScanFailure[] {
  return Array.isArray(value);
}

function sanitizeLoadedScanRequest(value: unknown): ScanRequest | undefined {
  if (!value || typeof value !== 'object') {
    return undefined;
  }

  const record = value as Record<string, unknown>;

  if (record.mode === 'sitemap' || typeof record.sitemapUrl === 'string') {
    return {
      mode: 'sitemap',
      sitemapUrl: typeof record.sitemapUrl === 'string' ? record.sitemapUrl : undefined
    };
  }

  if (isStringArray(record.urls)) {
    return { urls: record.urls };
  }

  if (typeof record.url === 'string') {
    return { url: record.url };
  }

  return undefined;
}

function sanitizeLoadedJob(value: unknown): ScanJob | null {
  if (!value || typeof value !== 'object') {
    return null;
  }

  const record = value as Record<string, unknown>;

  if (typeof record.id !== 'string' || !isScanJobStatus(record.status) || !isStringArray(record.urls) || typeof record.createdAt !== 'string') {
    return null;
  }

  const job: ScanJob = {
    id: record.id,
    status: record.status === 'running' ? 'queued' : record.status,
    urls: record.urls,
    createdAt: record.createdAt
  };
  const request = sanitizeLoadedScanRequest(record.request);

  if (request) {
    job.request = request;
  }

  if (typeof record.startedAt === 'string') {
    job.startedAt = record.startedAt;
  }

  if (typeof record.finishedAt === 'string') {
    job.finishedAt = record.finishedAt;
  }

  if (isScanResponseArray(record.results)) {
    job.results = record.results;
  }

  if (isScanFailureArray(record.failures)) {
    job.failures = record.failures;
  }

  if (typeof record.error === 'string') {
    job.error = record.error;
  }

  return job;
}

export function loadJobStore(): PersistedJobStore {
  const storePath = getStorePath();

  if (!fs.existsSync(storePath)) {
    return { nextJobNumber: 1, jobs: [] };
  }

  let decoded: Partial<PersistedJobStore>;

  try {
    const rawContents = fs.readFileSync(storePath, 'utf8');
    decoded = JSON.parse(rawContents) as Partial<PersistedJobStore>;
  } catch (error: unknown) {
    const message = error instanceof Error ? error.message : 'Unknown job store read error';
    console.error(`Failed to load scanner job store; starting with an empty store: ${message}`);

    return { nextJobNumber: 1, jobs: [] };
  }

  const jobs = Array.isArray(decoded.jobs)
    ? decoded.jobs.map(sanitizeLoadedJob).filter((job): job is ScanJob => Boolean(job))
    : [];
  const nextJobNumber = Number.isInteger(decoded.nextJobNumber) && Number(decoded.nextJobNumber) > 0
    ? Number(decoded.nextJobNumber)
    : deriveNextJobNumber(jobs);

  return {
    nextJobNumber: Math.max(nextJobNumber, deriveNextJobNumber(jobs)),
    jobs
  };
}

export function saveJobStore(scanJobs: Map<string, ScanJob>, nextJobNumber: number): void {
  const storePath = getStorePath();
  const storeDirectory = path.dirname(storePath);
  const tempStorePath = `${storePath}.tmp`;
  const payload: PersistedJobStore = {
    nextJobNumber,
    jobs: [...scanJobs.values()]
  };

  fs.mkdirSync(storeDirectory, { recursive: true });
  fs.writeFileSync(tempStorePath, JSON.stringify(payload, null, 2));
  fs.renameSync(tempStorePath, storePath);
}

function deriveNextJobNumber(jobs: ScanJob[]): number {
  let highestJobNumber = 0;

  for (const job of jobs) {
    const match = /^scan_(\d+)$/.exec(job.id);

    if (!match) {
      continue;
    }

    highestJobNumber = Math.max(highestJobNumber, Number(match[1]));
  }

  return highestJobNumber + 1;
}
