import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { CampaignFailureDialog } from "./campaign-failure-dialog";
import { CampaignList } from "./campaign-list";
import type { Campaign } from "~/data/types";
const { listCampaignRecipients } = vi.hoisted(() => ({ listCampaignRecipients: vi.fn() }));
vi.mock("~/utils/api-client", () => ({ apiClient: { listCampaignRecipients } }));
beforeEach(() => listCampaignRecipients.mockReset());
afterEach(cleanup);
const recipient = (name = "Review customer") => ({
  id: name,
  contactName: name,
  contactHandle: "919876543210",
  status: "failed",
  failureReason: "Meta 131042: Business eligibility payment issue. " + "Review payment settings. ".repeat(20),
});

it("shows complete failure reasons and contact handles", async () => {
  const record = recipient();
  listCampaignRecipients.mockResolvedValue([record]);
  render(<CampaignFailureDialog campaignId="recent" campaignName="Recent broadcast" open onClose={vi.fn()} />);
  expect(await screen.findByText(record.failureReason.trim())).toBeTruthy();
  expect(screen.getByText(record.contactHandle)).toBeTruthy();
});

it("reports request errors and retries without a false empty state", async () => {
  listCampaignRecipients.mockRejectedValueOnce(new Error("Connection lost")).mockResolvedValueOnce([recipient()]);
  render(<CampaignFailureDialog campaignId="recent" campaignName="Recent broadcast" open onClose={vi.fn()} />);
  expect(await screen.findByRole("alert")).toBeTruthy();
  expect(screen.queryByText("No failed recipients found.")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Retry" }));
  expect(await screen.findByText("Review customer")).toBeTruthy();
});

it("ignores an old campaign response after switching campaigns", async () => {
  let done!: (rows: ReturnType<typeof recipient>[]) => void;
  listCampaignRecipients
    .mockReturnValueOnce(
      new Promise((resolve) => {
        done = resolve;
      }),
    )
    .mockResolvedValueOnce([recipient("Current customer")]);
  const view = render(<CampaignFailureDialog campaignId="old" campaignName="Old" open onClose={vi.fn()} />);
  view.rerender(<CampaignFailureDialog campaignId="new" campaignName="New" open onClose={vi.fn()} />);
  await screen.findByText("Current customer");
  await act(async () => done([recipient("Old customer")]));
  expect(screen.queryByText("Old customer")).toBeNull();
});

it("opens failure details while a campaign is still active", async () => {
  listCampaignRecipients.mockResolvedValue([recipient()]);
  const campaign = {
    id: "active",
    name: "Sending campaign",
    channel: "whatsapp",
    status: "active",
    recipientCount: 2,
    failedCount: 1,
    deliveredCount: 0,
    readCount: 0,
    repliedCount: 0,
    message: "Hello",
  } as Campaign;
  render(<CampaignList campaigns={[campaign]} />);
  fireEvent.click(screen.getByText("1 failed"));
  expect(await screen.findByRole("dialog", { name: "Failed recipients — Sending campaign" })).toBeTruthy();
  expect(await screen.findByText("Review customer")).toBeTruthy();
});
