import { useState } from "react";
import {
  Alert,
  Box,
  Button,
  Checkbox,
  FormControlLabel,
  MenuItem,
  Paper,
  Stack,
  TextField,
  Typography,
} from "@mui/material";
import { metaAdsApi, type AdAccount, type AdSpec } from "~/utils/meta-ads-api";

export const placementLabels: Record<string, string> = {
  facebook_feed: "Facebook Feed",
  facebook_story: "Facebook Stories",
  facebook_reels: "Facebook Reels",
  instagram_feed: "Instagram Feed",
  instagram_story: "Instagram Stories",
  instagram_reels: "Instagram Reels",
  whatsapp_status: "WhatsApp Status",
};
export const positionsOf = (s: AdSpec) =>
  s.positions ?? s.placements.map((p) => (p === "whatsapp" ? "whatsapp_status" : `${p}_feed`));
export const campaignGoalLabel = (s: AdSpec) =>
  s.destination === "app"
    ? "App promotion"
    : s.destination === "catalog"
      ? "Catalog sales"
      : s.destination === "whatsapp"
        ? "WhatsApp conversations"
        : s.destination === "leadform"
          ? "Instant-form leads"
          : {
              traffic: "Website visits",
              sales: "Website purchases",
              leads: "Website lead conversions",
              awareness: "Awareness and reach",
              engagement: "Engagement",
              app_promotion: "App promotion",
            }[s.goal ?? "traffic"];
export function adsError(e: unknown) {
  const x = e as { message?: string; errors?: Record<string, string[]> };
  return (
    Object.values(x.errors ?? {})
      .flat()
      .join(" ") ||
    x.message ||
    "Meta could not complete this request. Try again."
  );
}

export function AssetPicker({
  account,
  kind,
  label,
  value,
  onChange,
  catalogId,
}: {
  account: AdAccount;
  kind: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  catalogId?: string;
}) {
  const [rows, setRows] = useState<Awaited<ReturnType<typeof metaAdsApi.assets>>>([]),
    [busy, setBusy] = useState(false),
    [error, setError] = useState("");
  return (
    <Stack spacing={1}>
      <TextField
        select
        label={label}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        fullWidth
        slotProps={{ select: { native: true }, inputLabel: { shrink: true } }}
      >
        <option value="">Select an asset</option>
        {value && !rows.some((r) => r.id === value) && <option value={value}>{value}</option>}
        {rows.map((r) => (
          <option key={r.id} value={r.id}>
            {r.name || r.title || r.id}
            {r.subtype ? ` · ${r.subtype}` : ""}
          </option>
        ))}
      </TextField>
      <Button
        disabled={busy}
        onClick={async () => {
          setBusy(true);
          setError("");
          try {
            const next =
              kind === "product_sets"
                ? await metaAdsApi.productSets(account.id, catalogId ?? "")
                : await metaAdsApi.assets(account.id, kind);
            setRows(
              kind === "images"
                ? next.flatMap((r) => ("url" in r && typeof r.url === "string" ? [{ ...r, id: r.url }] : []))
                : next,
            );
            if (!next.length)
              setError(
                "No accessible assets were returned. Check permissions or create an asset in the Assets tab, then load the library again.",
              );
          } catch (e) {
            setError(adsError(e));
          } finally {
            setBusy(false);
          }
        }}
      >
        {busy ? "Loading Meta assets…" : `Load ${kind.replaceAll("_", " ")} from Meta`}
      </Button>
      {error && <Alert severity="warning">{error}</Alert>}
    </Stack>
  );
}

function AudiencePicker({
  account,
  spec,
  onChange,
}: {
  account: AdAccount;
  spec: AdSpec;
  onChange: (patch: Partial<AdSpec>) => void;
}) {
  const [rows, setRows] = useState<Awaited<ReturnType<typeof metaAdsApi.assets>>>([]),
    [error, setError] = useState(""),
    [busy, setBusy] = useState(false);
  return (
    <Stack spacing={1}>
      <Typography component="h3" variant="subtitle2">
        Custom and lookalike audiences
      </Typography>
      <Typography variant="body2" color="text.secondary">
        Select accessible audiences or create one in the Assets tab. Meta determines eligibility for the selected
        objective and placements.
      </Typography>
      <Button
        disabled={busy}
        onClick={async () => {
          setBusy(true);
          setError("");
          try {
            const next = await metaAdsApi.assets(account.id, "audiences");
            setRows(next);
            if (!next.length)
              setError("No accessible custom or lookalike audiences. Create one in the Assets tab and reload.");
          } catch (e) {
            setError(adsError(e));
          } finally {
            setBusy(false);
          }
        }}
      >
        Load audiences from Meta
      </Button>
      {error && <Alert severity="warning">{error}</Alert>}
      <Typography variant="caption">
        Included: {(spec.customAudienceIds ?? []).join(", ") || "None"} · Excluded:{" "}
        {(spec.excludedAudienceIds ?? []).join(", ") || "None"}
      </Typography>
      {!!rows.length && (
        <Box sx={{ maxHeight: 260, overflowY: "auto" }}>
          {rows.map((row) => (
            <Paper variant="outlined" key={row.id} sx={{ p: 1.5, mb: 1 }}>
              <Typography variant="body2">
                {row.name} · {row.subtype}
              </Typography>
              {(
                [
                  ["customAudienceIds", "Include"],
                  ["excludedAudienceIds", "Exclude"],
                ] as const
              ).map(([key, label]) => (
                <FormControlLabel
                  key={key}
                  label={label}
                  control={
                    <Checkbox
                      checked={(spec[key] ?? []).includes(row.id)}
                      onChange={(_, on) => {
                        const opposite = key === "customAudienceIds" ? "excludedAudienceIds" : "customAudienceIds";
                        onChange({
                          [key]: on ? [...(spec[key] ?? []), row.id] : (spec[key] ?? []).filter((id) => id !== row.id),
                          [opposite]: (spec[opposite] ?? []).filter((id) => id !== row.id),
                        });
                      }}
                    />
                  }
                />
              ))}
            </Paper>
          ))}
        </Box>
      )}
    </Stack>
  );
}

export function AdsAdvancedFields({
  section,
  account,
  spec,
  onChange,
}: {
  section: "goal" | "audience" | "creative";
  account: AdAccount;
  spec: AdSpec;
  onChange: (patch: Partial<AdSpec>) => void;
}) {
  if (section === "goal") {
    const value = ["app", "catalog"].includes(spec.destination)
      ? spec.destination
      : spec.destination === "whatsapp"
        ? "whatsapp"
        : spec.destination === "leadform"
          ? "leadform"
          : (spec.goal ?? "traffic");
    return (
      <Stack spacing={2}>
        <TextField
          select
          label="Campaign goal"
          value={value}
          onChange={(e) => {
            const g = e.target.value;
            onChange({
              destination: ["app", "catalog", "whatsapp", "leadform"].includes(g)
                ? (g as AdSpec["destination"])
                : "website",
              goal:
                g === "app"
                  ? "app_promotion"
                  : g === "catalog"
                    ? "sales"
                    : g === "whatsapp"
                      ? "engagement"
                      : g === "leadform"
                        ? "leads"
                        : (g as AdSpec["goal"]),
              conversionEvent: g === "sales" ? "PURCHASE" : "LEAD",
              ...(g === "catalog"
                ? { format: "image", headline: "{{product.name}}", videoId: undefined, cards: undefined }
                : {}),
            });
          }}
          fullWidth
        >
          <MenuItem value="traffic">Website visits</MenuItem>
          <MenuItem value="whatsapp" disabled={!account.whatsappNumber}>
            WhatsApp conversations
          </MenuItem>
          <MenuItem value="sales">Website purchases</MenuItem>
          <MenuItem value="leads">Website lead conversions</MenuItem>
          <MenuItem value="leadform">Instant-form leads</MenuItem>
          <MenuItem value="awareness">Awareness and reach</MenuItem>
          <MenuItem value="app">App promotion</MenuItem>
          <MenuItem value="catalog">Catalog sales</MenuItem>
        </TextField>
        {value === "app" && (
          <>
            <AssetPicker
              account={account}
              kind="apps"
              label="Advertisable app"
              value={spec.appId ?? ""}
              onChange={(appId) => onChange({ appId })}
            />
            <TextField
              select
              label="App platform"
              value={spec.appPlatform ?? "ANDROID"}
              onChange={(e) => onChange({ appPlatform: e.target.value as "ANDROID" | "IOS" })}
            >
              <MenuItem value="ANDROID">Android</MenuItem>
              <MenuItem value="IOS">iOS (SKAdNetwork)</MenuItem>
            </TextField>
            <TextField
              label="Official app store URL"
              type="url"
              value={spec.storeUrl ?? ""}
              onChange={(e) => onChange({ storeUrl: e.target.value, appPlatform: spec.appPlatform ?? "ANDROID" })}
              helperText="Google Play or Apple App Store. Configure app events and measurement in Meta first."
            />
          </>
        )}
        {value === "catalog" && (
          <>
            <AssetPicker
              account={account}
              kind="catalogs"
              label="Product catalog"
              value={spec.catalogId ?? ""}
              onChange={(catalogId) => onChange({ catalogId, productSetId: "" })}
            />
            {spec.catalogId && (
              <AssetPicker
                key={spec.catalogId}
                account={account}
                kind="product_sets"
                catalogId={spec.catalogId}
                label="Product set"
                value={spec.productSetId ?? ""}
                onChange={(productSetId) => onChange({ productSetId })}
              />
            )}
            <Alert severity="info">
              Meta selects products and their images from this set. Product names and prices come from your synced
              catalog.
            </Alert>
          </>
        )}
        {["sales", "leads", "catalog"].includes(value) && (
          <>
            <AssetPicker
              account={account}
              kind="pixels"
              label="Meta Pixel"
              value={spec.pixelId ?? ""}
              onChange={(pixelId) => onChange({ pixelId })}
            />
            <Alert severity="info">
              Install the selected Pixel or Conversions API on your website and send the relevant events. Creating an ad
              does not install tracking.
            </Alert>
          </>
        )}
        {value === "leadform" && (
          <>
            <AssetPicker
              account={account}
              kind="forms"
              label="Page lead form"
              value={spec.leadFormId ?? ""}
              onChange={(leadFormId) => onChange({ leadFormId })}
            />
            <Typography variant="body2" color="text.secondary">
              Choose a published More volume form for WhatsApp Status. Page advertising permissions and the lead ads
              terms must be satisfied.
            </Typography>
          </>
        )}
      </Stack>
    );
  }
  if (section === "audience") {
    const chosen = positionsOf(spec),
      status = chosen.includes("whatsapp_status");
    return (
      <Stack spacing={2}>
        <Box>
          <Typography component="h3" variant="subtitle2">
            Placements
          </Typography>
          <Stack>
            {Object.entries(placementLabels).map(([key, label]) => (
              <FormControlLabel
                key={key}
                label={label}
                control={
                  <Checkbox
                    checked={chosen.includes(key)}
                    disabled={
                      !chosen.includes(key) &&
                      ((key.startsWith("instagram") && !account.instagramId) ||
                        (key === "whatsapp_status" && (!account.instagramId || !!spec.specialCategories.length)))
                    }
                    onChange={(_, on) => {
                      let next = on ? [...chosen, key] : chosen.filter((p) => p !== key);
                      if (on && key === "whatsapp_status" && !next.includes("instagram_story"))
                        next.push("instagram_story");
                      if (!on && key === "instagram_story") next = next.filter((p) => p !== "whatsapp_status");
                      onChange({
                        positions: next,
                        placements: [...new Set(next.map((p) => p.split("_")[0]))],
                        statusPolicyConfirmed: on && key === "whatsapp_status" ? false : spec.statusPolicyConfirmed,
                      });
                    }}
                  />
                }
              />
            ))}
          </Stack>
        </Box>
        {status && (
          <>
            <Alert severity="info">
              WhatsApp Status runs alongside Instagram Stories. Use 9:16 vertical media. Meta confirms final
              eligibility; a paused publication alone does not confirm Status delivery. Unknown-age users are excluded
              to preserve the adult audience.
            </Alert>
            <FormControlLabel
              label="This ad is not in an excluded sensitive or special category (including healthcare, pharmaceuticals, finance, housing, employment or political content)."
              control={
                <Checkbox
                  checked={!!spec.statusPolicyConfirmed}
                  onChange={(_, statusPolicyConfirmed) => onChange({ statusPolicyConfirmed })}
                />
              }
            />
          </>
        )}
        <AudiencePicker account={account} spec={spec} onChange={onChange} />
      </Stack>
    );
  }
  return (
    <Stack spacing={2}>
      <AssetPicker
        account={account}
        kind="images"
        label="Library image or thumbnail"
        value={spec.imageUrl}
        onChange={(imageUrl) => onChange({ imageUrl })}
      />
      <TextField
        select
        label="Creative format"
        value={spec.format ?? "image"}
        onChange={(e) => {
          const format = e.target.value as AdSpec["format"];
          onChange({
            format,
            ...(format !== "carousel" ? { cards: undefined } : {}),
            ...(format !== "video" ? { videoId: undefined } : {}),
            ...(format === "carousel" && !spec.cards?.length
              ? {
                  cards: [
                    { headline: "", imageUrl: "" },
                    { headline: "", imageUrl: "" },
                  ],
                }
              : {}),
          });
        }}
        fullWidth
      >
        <MenuItem value="image">Single image</MenuItem>
        <MenuItem value="video">Single video</MenuItem>
        <MenuItem value="carousel">Image carousel (2–10 cards)</MenuItem>
      </TextField>
      {spec.format === "video" && (
        <>
          <AssetPicker
            account={account}
            kind="videos"
            label="Meta video"
            value={spec.videoId ?? ""}
            onChange={(videoId) => onChange({ videoId })}
          />
          <Typography variant="body2" color="text.secondary">
            Use a fully processed ad-account video. Create videos in the Assets tab, then load them here. Supply a
            thumbnail below; Meta validates duration, aspect ratio and delivery compatibility.
          </Typography>
        </>
      )}
      {spec.format === "carousel" && (
        <>
          {(spec.cards ?? []).map((card, index) => (
            <Paper variant="outlined" sx={{ p: 2 }} key={index}>
              <Stack spacing={2}>
                <Typography variant="subtitle2">Card {index + 1}</Typography>
                <TextField
                  label={`Card ${index + 1} headline`}
                  value={card.headline}
                  onChange={(e) =>
                    onChange({
                      cards: spec.cards?.map((c, i) => (i === index ? { ...c, headline: e.target.value } : c)),
                    })
                  }
                />
                <TextField
                  label={`Card ${index + 1} image URL`}
                  type="url"
                  value={card.imageUrl}
                  onChange={(e) =>
                    onChange({
                      cards: spec.cards?.map((c, i) => (i === index ? { ...c, imageUrl: e.target.value } : c)),
                    })
                  }
                />
                <Button
                  disabled={(spec.cards?.length ?? 0) <= 2}
                  onClick={() => onChange({ cards: spec.cards?.filter((_, i) => i !== index) })}
                >
                  Remove card {index + 1}
                </Button>
              </Stack>
            </Paper>
          ))}
          <Button
            disabled={(spec.cards?.length ?? 0) >= 10}
            onClick={() => onChange({ cards: [...(spec.cards ?? []), { headline: "", imageUrl: "" }] })}
          >
            Add carousel card
          </Button>
        </>
      )}
    </Stack>
  );
}
