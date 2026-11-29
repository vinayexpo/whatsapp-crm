// @vitest-environment jsdom
import { useState } from "react";
import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { AdsAdSetsEditor } from "./ads-adsets-editor";
import { AdsAssetsWorkspace, AdsExperimentsWorkspace } from "./ads-workspace-tools";
import { AdsAdvancedFields } from "./ads-advanced-fields";
import { metaAdsApi, totalDailyBudget, type AdAccount, type AdOperation, type AdSpec } from "~/utils/meta-ads-api";

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});
const account = {
  id: "account",
  name: "Studio",
  currency: "INR",
  verifiedAt: "2026-11-29",
  instagramId: "123",
} as AdAccount;
const spec: AdSpec = {
  accountId: "account",
  name: "Campaign",
  destination: "website",
  dailyBudget: 50000,
  countries: ["IN"],
  ageMin: 18,
  ageMax: 65,
  placements: ["facebook"],
  startAt: null,
  endAt: "2026-12-30T10:00:00Z",
  headline: "Explore",
  message: "Explore our products",
  imageUrl: "https://example.com/image.jpg",
  websiteUrl: "https://example.com",
  cta: "LEARN_MORE",
  specialCategories: [],
};
function Sets() {
  const [s, set] = useState(spec);
  return (
    <>
      <AdsAdSetsEditor account={account} spec={s} onChange={(additionalAdSets) => set({ ...s, additionalAdSets })} />
      <output data-testid="spec">{JSON.stringify(s)}</output>
    </>
  );
}
it("builds independent ad-set budgets and removes a variant from the total", () => {
  render(<Sets />);
  fireEvent.click(screen.getByRole("button", { name: "Add ad set" }));
  expect(totalDailyBudget(JSON.parse(screen.getByTestId("spec").textContent!))).toBe(100000);
  fireEvent.click(screen.getByRole("button", { name: /2. Campaign/ }));
  fireEvent.change(screen.getByLabelText("Ad set 2 daily budget (INR)"), { target: { value: "250" } });
  expect(totalDailyBudget(JSON.parse(screen.getByTestId("spec").textContent!))).toBe(75000);
  fireEvent.click(screen.getByRole("button", { name: "Remove ad set 2" }));
  expect(totalDailyBudget(JSON.parse(screen.getByTestId("spec").textContent!))).toBe(50000);
});
it("requires asset review and respects cancellation before creating an asset", async () => {
  vi.spyOn(metaAdsApi, "operations").mockResolvedValue([]);
  const create = vi.spyOn(metaAdsApi, "createAsset").mockResolvedValue({ uuid: "op", state: "CREATED" } as AdOperation);
  render(<AdsAssetsWorkspace account={account} />);
  fireEvent.mouseDown(screen.getByRole("combobox", { name: "Asset type" }));
  fireEvent.click(screen.getByRole("option", { name: "Meta Pixel" }));
  fireEvent.change(screen.getByLabelText(/Asset name/), { target: { value: "Store pixel" } });
  fireEvent.click(screen.getByRole("button", { name: "Review asset" }));
  await screen.findByRole("dialog");
  fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(create).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "Review asset" }));
  fireEvent.click(await screen.findByRole("button", { name: "Create asset" }));
  await waitFor(() =>
    expect(create).toHaveBeenCalledWith(
      "account",
      expect.objectContaining({ kind: "pixel", name: "Store pixel", confirm: true, requestKey: expect.any(String) }),
    ),
  );
});
it("exposes app and catalog goal-specific assets without inventing provider IDs", () => {
  function Goals() {
    const [s, set] = useState(spec);
    return <AdsAdvancedFields section="goal" account={account} spec={s} onChange={(p) => set({ ...s, ...p })} />;
  }
  render(<Goals />);
  fireEvent.mouseDown(screen.getByRole("combobox", { name: "Campaign goal" }));
  fireEvent.click(screen.getByRole("option", { name: "App promotion" }));
  expect(screen.getByLabelText("Advertisable app")).toBeTruthy();
  expect(screen.getByLabelText("Official app store URL")).toBeTruthy();
  fireEvent.mouseDown(screen.getByRole("combobox", { name: "Campaign goal" }));
  fireEvent.click(screen.getByRole("option", { name: "Catalog sales" }));
  expect(screen.getByLabelText("Product catalog")).toBeTruthy();
  expect(screen.getByLabelText("Meta Pixel")).toBeTruthy();
});
it("keeps study registration behind review and disables an invalid audience allocation", async () => {
  const draft: AdOperation = {
    uuid: "study",
    kind: "experiment",
    name: "Audience study",
    state: "DRAFT",
    remote_id: null,
    error: null,
    result: null,
    specification: {
      variable: "audience",
      cells: [
        { name: "A", adsetId: "101", percentage: 50 },
        { name: "B", adsetId: "102", percentage: 50 },
      ],
    },
  };
  vi.spyOn(metaAdsApi, "operations").mockResolvedValue([draft]);
  vi.spyOn(metaAdsApi, "campaigns").mockResolvedValue({
    data: [],
    meta: { currentPage: 1, lastPage: 1, total: 0 },
    summary: { spend: 0, impressions: 0, clicks: 0, campaigns: 0 },
  });
  const publish = vi
    .spyOn(metaAdsApi, "publishExperiment")
    .mockResolvedValue({ ...draft, state: "CREATED", remote_id: "777" });
  render(<AdsExperimentsWorkspace account={account} />);
  fireEvent.change(screen.getByLabelText(/Cell 1 audience percentage/), { target: { value: "40" } });
  expect((screen.getByRole("button", { name: "Save experiment draft" }) as HTMLButtonElement).disabled).toBe(true);
  fireEvent.click(await screen.findByRole("button", { name: "Review registration" }));
  fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(publish).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "Review registration" }));
  fireEvent.click(await screen.findByRole("button", { name: "Register study" }));
  await waitFor(() => expect(publish).toHaveBeenCalledWith("study"));
});
