export type CampaignCounts = Record<"audience" | "sent" | "delivered" | "read" | "replied" | "failed", number>;
export type CampaignSender = { id: string; label: string; identifier: string | null };
export type WorkspaceCampaign = {
  id: string; name: string; channel: string; status: string;
  createdAt: string | null; scheduledAt: string | null; audienceName: string | null;
  template: string | null; configuredSender: CampaignSender | null; senders: CampaignSender[];
  canPreflight: boolean; testAvailable: boolean; counts: CampaignCounts;
};
export type WorkspaceCampaignData = {
  totals: CampaignCounts & { campaigns: number };
  trend: (CampaignCounts & { date: string })[];
  choices: { id: string; name: string }[];
  compared: { id: string; counts: CampaignCounts }[];
  senders: CampaignSender[];
  campaigns: WorkspaceCampaign[];
  meta: { page: number; lastPage: number; total: number };
  canManage: boolean; canRecover: boolean;
};

export const campaignMetrics = [
  { key: "audience", label: "Audience" },
  { key: "sent", label: "Sent", base: "audience", rate: "of audience" },
  { key: "delivered", label: "Delivered", base: "sent", rate: "of sent" },
  { key: "read", label: "Read", base: "delivered", rate: "of delivered" },
  { key: "replied", label: "Replied", base: "sent", rate: "of sent" },
  { key: "failed", label: "Failed", base: "audience", rate: "of audience" },
] as const;

export function campaignRate(count: number, base: number): string {
  return base > 0 ? new Intl.NumberFormat(undefined, { style: "percent", maximumFractionDigits: 1 }).format(count / base) : "Unavailable";
}

export function campaignSenderLabel(sender: CampaignSender): string {
  return sender.identifier && sender.identifier !== sender.label ? sender.label + " (" + sender.identifier + ")" : sender.label;
}
