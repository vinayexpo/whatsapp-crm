// @vitest-environment jsdom
import { useState } from "react";
import { afterEach, describe, it, expect, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { AdsAdvancedFields } from "./ads-advanced-fields";
import { AdsDeliveryTools } from "./ads-delivery-tools";
import { metaAdsApi, type AdAccount, type AdSpec, type AdCampaign } from "~/utils/meta-ads-api";
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});
const account = { id: "account", instagramId: "34567", whatsappNumber: "919876543210", currency: "INR" } as AdAccount;
const spec = {
  accountId: "account",
  name: "Campaign",
  destination: "website",
  placements: ["facebook"],
  countries: ["IN"],
  ageMin: 18,
  ageMax: 65,
  specialCategories: [],
  dailyBudget: 50000,
  startAt: null,
  endAt: new Date(Date.now() + 86400000).toISOString(),
  headline: "Collection",
  message: "Explore our collection.",
  imageUrl: "https://example.com/ad.jpg",
  websiteUrl: "https://example.com",
  cta: "LEARN_MORE",
} as AdSpec;
function Fields({ section }: { section: "goal" | "audience" | "creative" }) {
  const [s, set] = useState(spec);
  return (
    <>
      <AdsAdvancedFields section={section} account={account} spec={s} onChange={(p) => set((v) => ({ ...v, ...p }))} />
      <output data-testid="spec">{JSON.stringify(s)}</output>
    </>
  );
}
describe("Expanded Meta Ads", () => {
  it("pairs Status with Instagram Stories and removes Status when Stories is deselected", () => {
    render(<Fields section="audience" />);
    fireEvent.click(screen.getByRole("checkbox", { name: "WhatsApp Status" }));
    expect((screen.getByRole("checkbox", { name: "Instagram Stories" }) as HTMLInputElement).checked).toBe(true);
    let value = JSON.parse(screen.getByTestId("spec").textContent!);
    expect(value.placements).toEqual(["facebook", "whatsapp", "instagram"]);
    expect(value.statusPolicyConfirmed).toBe(false);
    fireEvent.click(screen.getByRole("checkbox", { name: "Instagram Stories" }));
    value = JSON.parse(screen.getByTestId("spec").textContent!);
    expect(value.positions).not.toContain("whatsapp_status");
  });
  it("loads account-owned videos and stores the selected Meta ID", async () => {
    vi.spyOn(metaAdsApi, "assets").mockResolvedValue([{ id: "999", title: "Vertical campaign" }]);
    render(<Fields section="creative" />);
    fireEvent.mouseDown(screen.getByRole("combobox", { name: "Creative format" }));
    fireEvent.click(screen.getByRole("option", { name: "Single video" }));
    fireEvent.click(screen.getByRole("button", { name: "Load videos from Meta" }));
    await screen.findByRole("option", { name: "Vertical campaign" });
    fireEvent.change(screen.getByLabelText("Meta video"), { target: { value: "999" } });
    expect(JSON.parse(screen.getByTestId("spec").textContent!).videoId).toBe("999");
    expect(metaAdsApi.assets).toHaveBeenCalledWith("account", "videos");
  });
  it("requires a separate review confirmation before enabling spend automation", async () => {
    const save = vi.spyOn(metaAdsApi, "automation").mockResolvedValue({ id: "campaign" } as AdCampaign),
      update = vi.fn();
    render(
      <AdsDeliveryTools
        campaign={{ id: "campaign", name: "Summer collection", remoteId: "111" } as AdCampaign}
        currency="INR"
        onUpdate={update}
      />,
    );
    fireEvent.click(screen.getByRole("checkbox", { name: "Enable automatic campaign pause" }));
    fireEvent.change(screen.getByLabelText("Campaign spend threshold (INR)"), { target: { value: "250" } });
    fireEvent.click(screen.getByRole("button", { name: "Review automation" }));
    expect(save).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(save).not.toHaveBeenCalled();
    await screen.findByRole("button", { name: "Review automation" });
    fireEvent.click(screen.getByRole("button", { name: "Review automation" }));
    fireEvent.click(screen.getByRole("button", { name: "Confirm automation" }));
    await waitFor(() => expect(save).toHaveBeenCalledWith("campaign", true, 25000));
    expect(update).toHaveBeenCalled();
  });
  it("does not present requested Status as confirmed delivery when effective placements are absent", async () => {
    vi.spyOn(metaAdsApi, "deliveryReport").mockResolvedValue({
      adsets: [
        {
          id: "222",
          name: "Audience",
          targeting: { whatsapp_positions: ["status"], effective_whatsapp_positions: [] },
        },
      ],
      rows: [],
      fetchedAt: new Date().toISOString(),
    });
    render(
      <AdsDeliveryTools
        campaign={{ id: "campaign", name: "Campaign" } as AdCampaign}
        currency="INR"
        onUpdate={vi.fn()}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: "Load placement report" }));
    await screen.findByText(/Status is not confirmed in the returned effective placements/);
    expect(screen.getByText("Meta returned no placement results for this period.")).toBeTruthy();
  });
});
