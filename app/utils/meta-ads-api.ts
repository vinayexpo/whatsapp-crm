export type AdsReadiness = {
  checkedAt: string;
  platforms: Record<"facebook" | "instagram" | "whatsapp", {
    ready: boolean;
    steps: { label: string; done: boolean }[];
    error: string | null;
    linkedId?: string | null;
    linkedNumber?: string | null;
  }>;
};
import { apiRequest } from "./api-client";
export type AdAccount = {
  id: string;
  name: string;
  metaAccountId: string;
  pageId: string;
  instagramId: string | null;
  whatsappNumber: string | null;
  currency: string | null;
  timezone: string | null;
  verifiedAt: string | null;
  syncedAt: string | null;
  syncError: string | null;
  autoSync?: boolean;
  readiness?: AdsReadiness | null;
};
export type AdSpec = {
  accountId: string;
  name: string;
  destination: "website" | "whatsapp" | "leadform" | "app" | "catalog";
  dailyBudget: number;
  countries: string[];
  ageMin: number;
  ageMax: number;
  placements: string[];
  startAt: string | null;
  endAt: string;
  headline: string;
  message: string;
  imageUrl: string;
  websiteUrl: string;
  cta: string;
  specialCategories: string[];
  positions?: string[];
  format?: "image" | "video" | "carousel";
  videoId?: string;
  cards?: { headline: string; imageUrl: string }[];
  goal?: "traffic" | "engagement" | "sales" | "leads" | "awareness" | "app_promotion";
  appId?: string;
  storeUrl?: string;
  appPlatform?: "ANDROID" | "IOS";
  catalogId?: string;
  productSetId?: string;
  additionalAdSets?: AdSetDraft[];
  pixelId?: string;
  conversionEvent?: string;
  leadFormId?: string;
  customAudienceIds?: string[];
  excludedAudienceIds?: string[];
  statusPolicyConfirmed?: boolean;
};
export type AdSetDraft = Pick<
  AdSpec,
  | "name"
  | "dailyBudget"
  | "countries"
  | "ageMin"
  | "ageMax"
  | "placements"
  | "positions"
  | "customAudienceIds"
  | "excludedAudienceIds"
  | "headline"
  | "message"
  | "imageUrl"
  | "format"
  | "videoId"
  | "cards"
  | "statusPolicyConfirmed"
>;
export const totalDailyBudget = (s: AdSpec) =>
  s.dailyBudget + (s.additionalAdSets ?? []).reduce((n, child) => n + child.dailyBudget, 0);
export type AdOperation = {
  uuid: string;
  kind: string;
  name: string;
  state: string;
  remote_id: string | null;
  error: string | null;
  specification: Record<string, unknown>;
  result: Record<string, unknown> | null;
};
export type AdInsights = {
  spend?: string;
  impressions?: string;
  clicks?: string;
  reach?: string;
  ctr?: string;
  cpc?: string;
  date_start?: string;
  date_stop?: string;
  actions?: { action_type: string; value: string }[];
};
export type AdCampaign = {
  id: string;
  accountId: string;
  name: string;
  objective: string;
  state: string;
  remoteId: string | null;
  adsetId: string | null;
  adId: string | null;
  creativeId: string | null;
  status: string | null;
  specification: AdSpec | null;
  insights: AdInsights | null;
  lastError: string | null;
  syncedAt: string | null;
  metaSnapshot?: { campaign: MetaObject; adsets: MetaObject[]; ads: MetaObject[] } | null;
  pendingChanges?: Record<string, Record<string, { base: unknown; value: unknown }>>;
  syncConflicts?: { key: string; field: string; base: unknown; meta: unknown; local: unknown; missing: boolean }[];
  syncState?: string;
  syncError?: string | null;
  syncRevision?: string;
  automation?: {
    enabled: boolean;
    limitMinor: number;
    error?: string;
    checkedAt?: string;
    triggeredAt?: string;
    observedSpend?: number;
  } | null;
};
export type MetaObject = {
  id: string;
  name: string;
  status?: string;
  objective?: string;
  daily_budget?: string;
  lifetime_budget?: string;
  end_time?: string;
  start_time?: string;
  special_ad_categories?: string[];
  targeting?: {
    geo_locations?: { countries?: string[]; [key: string]: unknown };
    age_min?: number;
    age_max?: number;
    [key: string]: unknown;
  };
  [key: string]: unknown;
};
export type AdObject = {
  id: string;
  name: string;
  status: string;
  effective_status: string;
  daily_budget?: string;
  start_time?: string;
  end_time?: string;
  creative?: { id: string; title?: string; body?: string; image_url?: string; thumbnail_url?: string };
  issues_info?: { error_message?: string }[];
};
export type AdLaunchCheck = {
  checks: { label: string; passed: boolean; detail: string }[];
  checkedAt: string;
};
export type AdHierarchy = { adsets: AdObject[]; ads: AdObject[] };
export type AdsPage = {
  data: AdCampaign[];
  meta: { currentPage: number; lastPage: number; total: number };
  summary: { spend: number; impressions: number; clicks: number; campaigns: number };
};
const request = async <T>(path: string, method = "GET", body?: object) =>
  (await apiRequest<{ data: T }>(`/api/v1/ads/${path}`, { method, ...(body ? { body: JSON.stringify(body) } : {}) }))
    .data;
export const metaAdsApi = {
  operations: (id: string) => request<AdOperation[]>(`accounts/${id}/operations`),
  createAsset: (id: string, body: object) => request<AdOperation>(`accounts/${id}/assets`, "POST", body),
  productSets: (id: string, catalogId: string) =>
    request<{ id: string; name?: string }[]>(`accounts/${id}/product-sets?catalogId=${encodeURIComponent(catalogId)}`),
  saveExperiment: (id: string, body: object, experimentId?: string) =>
    request<AdOperation>(
      `accounts/${id}/experiments${experimentId ? `/${experimentId}` : ""}`,
      experimentId ? "PATCH" : "POST",
      body,
    ),
  syncExperiments: (id: string) => request(`accounts/${id}/experiments/sync`, "POST"),
  publishExperiment: (id: string) => request<AdOperation>(`experiments/${id}/publish`, "POST", { confirm: true }),
  experimentResults: (id: string) => request<AdOperation>(`experiments/${id}/results`),
  deleteExperiment: (id: string) => request(`experiments/${id}`, "DELETE"),
  assets: (id: string, kind: string) =>
    request<{ id: string; name?: string; title?: string; subtype?: string; status?: unknown }[]>(
      `accounts/${id}/assets?kind=${kind}`,
    ),
  deliveryReport: (id: string, period: string) =>
    request<{
      adsets: MetaObject[];
      rows: (AdInsights & { publisher_platform: string; platform_position: string })[];
      fetchedAt: string;
    }>(`campaigns/${id}/delivery-report?period=${period}`),
  automation: (id: string, enabled: boolean, limitMinor: number) =>
    request<AdCampaign>(`campaigns/${id}/automation`, "PATCH", { enabled, limitMinor, confirm: true }),
  aiDraft: (body: object) =>
    request<{ proposal: AdSpec; rationale: string; warnings: string[] }>("ai/draft", "POST", body),
  syncSettings: (id: string, autoSync: boolean) => request(`accounts/${id}/sync-settings`, "PATCH", { autoSync }),
  pull: (id: string) => request<AdCampaign>(`campaigns/${id}/pull`, "POST"),
  stage: (id: string, body: object) => request<AdCampaign>(`campaigns/${id}/changes`, "PATCH", body),
  resolve: (id: string, body: object) => request<AdCampaign>(`campaigns/${id}/resolve`, "POST", body),
  push: (id: string, revision: string) => request(`campaigns/${id}/push`, "POST", { revision, confirm: true }),
  accounts: () => request<AdAccount[]>("accounts"),
  saveAccount: (body: object, id?: string) =>
    request<AdAccount>(id ? `accounts/${id}` : "accounts", id ? "PATCH" : "POST", body),
  deleteAccount: (id: string) => request(`accounts/${id}`, "DELETE"),
  verify: (id: string) => request<{ account: string; page: string }>(`accounts/${id}/verify`, "POST"),
  sync: (id: string) => request(`accounts/${id}/sync`, "POST"),
  campaigns: (accountId: string, page = 1, search = "") =>
    apiRequest<AdsPage>(`/api/v1/ads/campaigns?${new URLSearchParams({ accountId, page: String(page), search })}`),
  save: (body: AdSpec, id?: string) =>
    request<AdCampaign>(id ? `campaigns/${id}` : "campaigns", id ? "PATCH" : "POST", body),
  duplicate: (id: string) => request<AdCampaign>(`campaigns/${id}/duplicate`, "POST"),
  remove: (id: string) => request(`campaigns/${id}`, "DELETE"),
  publish: (id: string) => request(`campaigns/${id}/publish`, "POST"),
  status: (id: string, status: string) =>
    request<AdCampaign>(`campaigns/${id}/status`, "PATCH", { status, confirm: true }),
  budget: (id: string, dailyBudget: number) =>
    request<AdCampaign>(`campaigns/${id}/budget`, "PATCH", { dailyBudget, confirm: true }),
  launchCheck: (id: string) => request<AdLaunchCheck>("campaigns/" + id + "/launch-check"),
  details: (id: string) => request<AdHierarchy>(`campaigns/${id}/details`),
  objectStatus: (id: string, kind: string, objectId: string, status: string) =>
    request(`campaigns/${id}/objects/status`, "PATCH", { kind, objectId, status, confirm: true }),
};
