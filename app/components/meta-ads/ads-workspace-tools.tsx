import { useEffect, useMemo, useState } from "react";
import {
  Alert,
  Box,
  Button,
  Chip,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Divider,
  MenuItem,
  Paper,
  Stack,
  TextField,
  Typography,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
} from "@mui/material";
import { metaAdsApi, type AdAccount, type AdCampaign, type AdObject, type AdOperation } from "~/utils/meta-ads-api";
import { adsError, AssetPicker } from "./ads-advanced-fields";

const assetNames: Record<string, string> = {
  image: "Image",
  video: "Video",
  pixel: "Meta Pixel",
  form: "Lead form (More volume)",
  website_audience: "Website audience",
  lookalike: "Lookalike audience",
  product_set: "Product set",
};
function MetaStudyResults({ result }: { result: Record<string, unknown> | null }) {
  const rows: { label: string; value: string }[] = [];
  const label = (s: string) => s.replaceAll("_", " ").replace(/\b\w/g, (c) => c.toUpperCase());
  function visit(value: unknown, path: string) {
    if (Array.isArray(value)) value.forEach((v, i) => visit(v, `${path} ${i + 1}`));
    else if (value && typeof value === "object")
      Object.entries(value).forEach(([k, v]) => visit(v, path ? `${path} · ${label(k)}` : label(k)));
    else if (value !== undefined && value !== null)
      rows.push({ label: path, value: typeof value === "boolean" ? (value ? "Yes" : "No") : String(value) });
  }
  visit(result?.objectives ?? [], "Objective");
  return (
    <Stack spacing={2}>
      <Typography variant="body2">Last fetched: {String(result?.fetchedAt ?? "Not available")}</Typography>
      {!rows.length ? (
        <Typography color="text.secondary">
          Meta has not returned objective results for this study yet. Allow time for delivery and measurement, then
          refresh.
        </Typography>
      ) : (
        <TableContainer>
          <Table size="small" aria-label="Meta experiment results">
            <TableHead>
              <TableRow>
                <TableCell>Reported metric</TableCell>
                <TableCell>Value</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {rows.map((r, i) => (
                <TableRow key={i}>
                  <TableCell sx={{ whiteSpace: "normal", overflowWrap: "anywhere" }}>{r.label}</TableCell>
                  <TableCell sx={{ whiteSpace: "normal", overflowWrap: "anywhere" }}>{r.value}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </TableContainer>
      )}
    </Stack>
  );
}
function OperationList({ rows }: { rows: AdOperation[] }) {
  return (
    <Stack spacing={2}>
      {rows.map((o) => (
        <Paper key={o.uuid} variant="outlined" sx={{ p: 2 }}>
          <Stack direction="row" spacing={1} sx={{ flexWrap: "wrap", alignItems: "center" }}>
            <Typography sx={{ fontWeight: 700, overflowWrap: "anywhere" }}>{o.name}</Typography>
            <Chip size="small" label={o.state.replaceAll("_", " ")} />
          </Stack>
          <Typography variant="body2" sx={{ mt: 1, overflowWrap: "anywhere" }}>
            {assetNames[o.kind] ?? "Experiment"}
            {o.remote_id ? ` · Meta ID: ${o.remote_id}` : " · Unpublished"}
          </Typography>
          {o.error && (
            <Alert severity="warning" sx={{ mt: 2 }}>
              {o.error}
            </Alert>
          )}
          {o.kind === "image" && o.result && (
            <Typography variant="body2" sx={{ overflowWrap: "anywhere", mt: 1 }}>
              Image URL:{" "}
              {String(
                Object.values((o.result.images as Record<string, { url?: string }>) ?? {})[0]?.url ??
                  "Load the Meta image library to see its URL.",
              )}
            </Typography>
          )}
          {o.kind === "video" && o.state === "CREATED" && (
            <Typography variant="caption">
              Meta may still be processing this video. Load the video library before using it.
            </Typography>
          )}
        </Paper>
      ))}
    </Stack>
  );
}

export function AdsAssetsWorkspace({ account }: { account: AdAccount }) {
  const [kind, setKind] = useState("image"),
    [name, setName] = useState("");
  const [fields, setFields] = useState<Record<string, string>>({
    locale: "en_US",
    retentionDays: "30",
    country: "IN",
    ratio: "0.01",
  });
  const [questions, setQuestions] = useState("FULL_NAME,EMAIL,PHONE"),
    [bytes, setBytes] = useState("");
  const [rows, setRows] = useState<AdOperation[]>([]),
    [busy, setBusy] = useState(false),
    [error, setError] = useState(""),
    [notice, setNotice] = useState(""),
    [review, setReview] = useState(false);
  const [requestKey, setRequestKey] = useState(() => crypto.randomUUID());
  const [library, setLibrary] = useState("images"),
    [assets, setAssets] = useState<Awaited<ReturnType<typeof metaAdsApi.assets>>>([]);
  async function load() {
    try {
      setRows((await metaAdsApi.operations(account.id)).filter((o) => o.kind !== "experiment"));
    } catch (e) {
      setError(adsError(e));
    }
  }
  useEffect(() => {
    void load();
  }, [account.id]);
  const update = (key: string, value: string) => {
    setFields((s) => ({ ...s, [key]: value }));
    setRequestKey(crypto.randomUUID());
  };
  const field = (key: string, label: string, type = "text", helperText?: string) => (
    <TextField
      required
      label={label}
      type={type}
      value={fields[key] ?? ""}
      onChange={(e) => update(key, e.target.value)}
      helperText={helperText}
    />
  );
  return (
    <Stack spacing={3}>
      <Box>
        <Typography component="h2" variant="h5">
          Assets
        </Typography>
        <Typography color="text.secondary" sx={{ mt: 1 }}>
          Create reusable assets in the connected Meta account. Select them in your campaign after Meta confirms
          availability.
        </Typography>
      </Box>
      {error && (
        <Alert severity="error" onClose={() => setError("")}>
          {error}
        </Alert>
      )}
      {notice && <Alert severity="success">{notice}</Alert>}
      <Paper variant="outlined" sx={{ p: { xs: 2, sm: 3 } }}>
        <Stack
          component="form"
          spacing={3}
          onSubmit={(e) => {
            e.preventDefault();
            setReview(true);
          }}
        >
          <Typography component="h3" variant="h6">
            Create an asset
          </Typography>
          <TextField
            select
            label="Asset type"
            value={kind}
            onChange={(e) => {
              setKind(e.target.value);
              setRequestKey(crypto.randomUUID());
              setError("");
            }}
          >
            {Object.entries(assetNames).map(([value, label]) => (
              <MenuItem key={value} value={value}>
                {label}
              </MenuItem>
            ))}
          </TextField>
          <TextField
            required
            label="Asset name"
            value={name}
            onChange={(e) => {
              setName(e.target.value);
              setRequestKey(crypto.randomUUID());
            }}
            slotProps={{ htmlInput: { maxLength: 150 } }}
          />
          {kind === "image" && (
            <Stack spacing={1}>
              <Typography variant="body2">
                JPEG or PNG, up to 4 MB. The image becomes available in this Meta account’s library.
              </Typography>
              <TextField
                type="file"
                label="Image file"
                slotProps={{ inputLabel: { shrink: true }, htmlInput: { accept: "image/jpeg,image/png" } }}
                onChange={async (e) => {
                  const file = (e.target as HTMLInputElement).files?.[0];
                  setBytes("");
                  setRequestKey(crypto.randomUUID());
                  if (!file) return;
                  if (file.size > 4194304) {
                    setError("Choose an image no larger than 4 MB.");
                    return;
                  }
                  const reader = new FileReader();
                  reader.onload = () => setBytes(String(reader.result).split(",")[1] ?? "");
                  reader.readAsDataURL(file);
                }}
                required
              />
            </Stack>
          )}
          {kind === "video" &&
            field(
              "url",
              "Public HTTPS video URL",
              "url",
              "Meta downloads and processes this video. Use a direct video file URL that Meta can access.",
            )}
          {kind === "form" && (
            <>
              {field("privacyUrl", "Privacy policy URL", "url")}
              <TextField
                select
                label="Form language"
                value={fields.locale}
                onChange={(e) => update("locale", e.target.value)}
              >
                <MenuItem value="en_US">English (US)</MenuItem>
                <MenuItem value="en_GB">English (UK)</MenuItem>
                <MenuItem value="hi_IN">Hindi</MenuItem>
              </TextField>
              <TextField
                label="Contact fields"
                value={questions}
                onChange={(e) => {
                  setQuestions(e.target.value);
                  setRequestKey(crypto.randomUUID());
                }}
                helperText="Comma-separated: FULL_NAME, EMAIL, PHONE. Creating the form does not collect or send leads."
                required
              />
            </>
          )}
          {kind === "website_audience" && (
            <>
              <AssetPicker
                account={account}
                kind="pixels"
                label="Source Pixel"
                value={fields.pixelId ?? ""}
                onChange={(v) => update("pixelId", v)}
              />
              {field(
                "retentionDays",
                "Retention days",
                "number",
                "All PageView visitors, 1–180 days. Pixel events and accepted Meta audience terms are required.",
              )}
            </>
          )}
          {kind === "lookalike" && (
            <>
              <AssetPicker
                account={account}
                kind="audiences"
                label="Source audience"
                value={fields.audienceId ?? ""}
                onChange={(v) => update("audienceId", v)}
              />
              {field("country", "Country code")}
              {field(
                "ratio",
                "Audience ratio",
                "number",
                "0.01 means the closest 1%; maximum 0.20. Meta validates source audience eligibility.",
              )}
            </>
          )}
          {kind === "product_set" && (
            <>
              <AssetPicker
                account={account}
                kind="catalogs"
                label="Source catalog"
                value={fields.catalogId ?? ""}
                onChange={(v) => update("catalogId", v)}
              />
              {field(
                "retailerIds",
                "Product retailer IDs",
                "text",
                "Separate product IDs with commas. These must match the retailer IDs in the catalog.",
              )}
            </>
          )}
          <Button
            type="submit"
            variant="contained"
            disabled={busy || !account.verifiedAt || (kind === "image" && !bytes)}
            sx={{ alignSelf: "flex-start" }}
          >
            Review asset
          </Button>
        </Stack>
      </Paper>
      <Paper variant="outlined" sx={{ p: { xs: 2, sm: 3 } }}>
        <Stack spacing={2}>
          <Typography component="h3" variant="h6">
            Meta asset library
          </Typography>
          <Stack direction={{ xs: "column", sm: "row" }} spacing={2}>
            <TextField
              select
              label="Library"
              fullWidth
              value={library}
              onChange={(e) => {
                setLibrary(e.target.value);
                setAssets([]);
              }}
            >
              {["images", "videos", "pixels", "forms", "audiences", "apps", "catalogs"].map((k) => (
                <MenuItem key={k} value={k}>
                  {k[0].toUpperCase() + k.slice(1)}
                </MenuItem>
              ))}
            </TextField>
            <Button
              disabled={busy || !account.verifiedAt}
              onClick={async () => {
                setBusy(true);
                setError("");
                try {
                  const next = await metaAdsApi.assets(account.id, library);
                  setAssets(next);
                  if (!next.length) setNotice("No accessible assets returned for this library.");
                } catch (e) {
                  setError(adsError(e));
                } finally {
                  setBusy(false);
                }
              }}
            >
              Load library
            </Button>
          </Stack>
          {assets.map((a, i) => (
            <Box key={a.id ?? i} sx={{ py: 1, overflowWrap: "anywhere" }}>
              <Typography sx={{ fontWeight: 600 }}>{a.name ?? a.title ?? a.id}</Typography>
              <Typography variant="body2">{a.id}</Typography>
              {"url" in a && <Typography variant="body2">{String(a.url)}</Typography>}
              {"status" in a && <Typography variant="caption">{JSON.stringify(a.status)}</Typography>}
            </Box>
          ))}
        </Stack>
      </Paper>
      <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center" }}>
        <Typography component="h3" variant="h6">
          Creation history
        </Typography>
        <Button disabled={busy} onClick={() => void load()}>
          Refresh history
        </Button>
      </Stack>
      {!rows.length && (
        <Typography color="text.secondary">
          Assets you create here will appear with their Meta IDs and confirmation status.
        </Typography>
      )}
      <OperationList rows={rows} />
      <Dialog open={review} onClose={() => !busy && setReview(false)} maxWidth="sm" fullWidth>
        <DialogTitle>Create {assetNames[kind].toLowerCase()} in Meta?</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ pt: 1 }}>
            <Typography>
              {name} · {account.name}
            </Typography>
            <Typography>
              This creates a reusable asset in the connected account. It does not activate an ad. Check the source,
              privacy policy and details before confirming.
            </Typography>
            {kind !== "image" && (
              <Typography variant="body2" sx={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>
                {Object.entries(fields)
                  .filter(([k]) =>
                    (
                      ({
                        video: ["url"],
                        form: ["privacyUrl", "locale"],
                        pixel: [],
                        website_audience: ["pixelId", "retentionDays"],
                        lookalike: ["audienceId", "country", "ratio"],
                        product_set: ["catalogId", "retailerIds"],
                      })[kind] ?? []
                    ).includes(k),
                  )
                  .map(
                    ([k, v]) =>
                      `${({ url: "Video URL", privacyUrl: "Privacy policy", locale: "Language", pixelId: "Source Pixel", retentionDays: "Retention days", audienceId: "Source audience", country: "Country", ratio: "Audience ratio", catalogId: "Source catalog", retailerIds: "Product IDs" } as Record<string, string>)[k] ?? k}: ${v}`,
                  )
                  .join("\n")}
                {kind === "form" ? `\nContact fields: ${questions}` : ""}
              </Typography>
            )}
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button disabled={busy} onClick={() => setReview(false)}>
            Cancel
          </Button>
          <Button
            disabled={busy}
            variant="contained"
            onClick={async () => {
              setBusy(true);
              setError("");
              try {
                const payload: Record<string, unknown> = { kind, name, requestKey, confirm: true };
                if (kind === "image") payload.bytes = bytes;
                if (kind === "video") payload.url = fields.url;
                if (kind === "form")
                  Object.assign(payload, {
                    privacyUrl: fields.privacyUrl,
                    locale: fields.locale,
                    questions: questions
                      .split(",")
                      .map((v) => v.trim())
                      .filter(Boolean),
                  });
                if (kind === "website_audience")
                  Object.assign(payload, { pixelId: fields.pixelId, retentionDays: Number(fields.retentionDays) });
                if (kind === "lookalike")
                  Object.assign(payload, {
                    audienceId: fields.audienceId,
                    country: fields.country,
                    ratio: Number(fields.ratio),
                  });
                if (kind === "product_set")
                  Object.assign(payload, {
                    catalogId: fields.catalogId,
                    retailerIds: fields.retailerIds
                      ?.split(",")
                      .map((v) => v.trim())
                      .filter(Boolean),
                  });
                const o = await metaAdsApi.createAsset(account.id, payload);
                setNotice(
                  o.state === "CREATED"
                    ? "Asset created in Meta. Reload the relevant library before selecting it."
                    : "Creation requires review. Inspect the history and Meta before submitting another copy.",
                );
                setReview(false);
                await load();
              } catch (e) {
                setError(adsError(e));
                setReview(false);
                await load();
              } finally {
                setBusy(false);
              }
            }}
          >
            {busy ? "Creating…" : "Create asset"}
          </Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
}

type Cell = { name: string; adsetId: string; percentage: number };
export function AdsExperimentsWorkspace({ account }: { account: AdAccount }) {
  const [rows, setRows] = useState<AdOperation[]>([]),
    [campaigns, setCampaigns] = useState<AdCampaign[]>([]),
    [sets, setSets] = useState<AdObject[]>([]);
  const [name, setName] = useState(""),
    [campaignId, setCampaignId] = useState(""),
    [variable, setVariable] = useState("audience"),
    [startAt, setStart] = useState(""),
    [endAt, setEnd] = useState("");
  const [cells, setCells] = useState<Cell[]>([
    { name: "Group A", adsetId: "", percentage: 50 },
    { name: "Group B", adsetId: "", percentage: 50 },
  ]);
  const draftKey = useMemo(() => crypto.randomUUID(), [name, campaignId, variable, startAt, endAt, cells]);
  const [editing, setEditing] = useState<string | undefined>();
  const [campaignSearch, setCampaignSearch] = useState("");
  const [busy, setBusy] = useState(false),
    [error, setError] = useState(""),
    [notice, setNotice] = useState(""),
    [review, setReview] = useState<AdOperation | null>(null),
    [report, setReport] = useState<AdOperation | null>(null);
  async function load() {
    try {
      setRows((await metaAdsApi.operations(account.id)).filter((o) => o.kind === "experiment"));
    } catch (e) {
      setError(adsError(e));
    }
  }
  useEffect(() => {
    void load();
    void metaAdsApi
      .campaigns(account.id)
      .then((p) =>
        setCampaigns(p.data.filter((c) => c.remoteId && !["QUEUED", "PUBLISHING", "NEEDS_REVIEW"].includes(c.state))),
      )
      .catch((e) => setError(adsError(e)));
  }, [account.id]);
  async function run(action: () => Promise<unknown>, message: string) {
    setBusy(true);
    setError("");
    try {
      await action();
      setNotice(message);
      await load();
    } catch (e) {
      setError(adsError(e));
    } finally {
      setBusy(false);
    }
  }
  return (
    <Stack spacing={3}>
      <Box>
        <Typography component="h2" variant="h5">
          Experiments
        </Typography>
        <Typography color="text.secondary" sx={{ mt: 1 }}>
          Compare one variable across mutually exclusive Meta audiences. Register the study while the campaign is
          paused, then review activation separately.
        </Typography>
      </Box>
      <Alert severity="info">
        WhatsApp Status cannot be included in A/B experiments. Keep other variables equal and choose a long enough
        schedule and budget for useful results. Meta determines eligibility and statistical significance.
      </Alert>
      {error && (
        <Alert severity="error" onClose={() => setError("")}>
          {error}
        </Alert>
      )}
      {notice && <Alert severity="success">{notice}</Alert>}
      <Paper variant="outlined" sx={{ p: { xs: 2, sm: 3 } }}>
        <Stack
          component="form"
          id="ads-experiment-form"
          spacing={3}
          onSubmit={(e) => {
            e.preventDefault();
            void run(async () => {
              const saved = await metaAdsApi.saveExperiment(
                account.id,
                {
                  requestKey: draftKey,
                  name,
                  campaignId,
                  variable,
                  startAt: new Date(startAt).toISOString(),
                  endAt: new Date(endAt).toISOString(),
                  cells,
                },
                editing,
              );
              setEditing(saved.uuid);
            }, "Experiment draft saved. Review it below before registering in Meta.");
          }}
        >
          <Typography component="h3" variant="h6">
            {editing ? "Edit experiment draft" : "New A/B experiment"}
          </Typography>
          <TextField label="Experiment name" value={name} onChange={(e) => setName(e.target.value)} required />
          <Stack direction={{ xs: "column", sm: "row" }} spacing={2}>
            <TextField
              fullWidth
              label="Find a campaign"
              value={campaignSearch}
              onChange={(e) => setCampaignSearch(e.target.value)}
            />
            <Button
              disabled={busy}
              onClick={() =>
                void run(async () => {
                  const p = await metaAdsApi.campaigns(account.id, 1, campaignSearch);
                  setCampaigns(
                    p.data.filter((c) => c.remoteId && !["QUEUED", "PUBLISHING", "NEEDS_REVIEW"].includes(c.state)),
                  );
                }, "Campaign search updated.")
              }
            >
              Search campaigns
            </Button>
          </Stack>
          <TextField
            select
            label="Published campaign"
            value={campaignId}
            required
            onChange={async (e) => {
              const id = e.target.value;
              setCampaignId(id);
              setSets([]);
              setCells((c) => c.map((v) => ({ ...v, adsetId: "" })));
              setBusy(true);
              try {
                setSets((await metaAdsApi.details(id)).adsets);
              } catch (e) {
                setError(adsError(e));
              } finally {
                setBusy(false);
              }
            }}
          >
            {campaignId && !campaigns.some((c) => c.id === campaignId) && (
              <MenuItem value={campaignId}>Saved campaign · {campaignId}</MenuItem>
            )}
            {campaigns.map((c) => (
              <MenuItem value={c.id} key={c.id}>
                {c.name}
              </MenuItem>
            ))}
          </TextField>
          {!campaigns.length && (
            <Typography color="text.secondary">
              Publish a paused campaign with at least two ad sets first. Refresh this page after publishing.
            </Typography>
          )}
          <TextField select label="Variable to compare" value={variable} onChange={(e) => setVariable(e.target.value)}>
            {["audience", "creative", "placement", "optimization"].map((v) => (
              <MenuItem value={v} key={v}>
                {v[0].toUpperCase() + v.slice(1)}
              </MenuItem>
            ))}
          </TextField>
          <Stack direction={{ xs: "column", sm: "row" }} spacing={2}>
            <TextField
              fullWidth
              required
              type="datetime-local"
              label="Study starts"
              value={startAt}
              onChange={(e) => setStart(e.target.value)}
              slotProps={{ inputLabel: { shrink: true } }}
            />
            <TextField
              fullWidth
              required
              type="datetime-local"
              label="Study ends"
              value={endAt}
              onChange={(e) => setEnd(e.target.value)}
              slotProps={{ inputLabel: { shrink: true } }}
            />
          </Stack>
          {cells.map((cell, i) => (
            <Stack key={i} spacing={2} sx={{ pt: 2, borderTop: 1, borderColor: "divider" }}>
              <TextField
                label={`Cell ${i + 1} name`}
                value={cell.name}
                required
                onChange={(e) => setCells((c) => c.map((v, n) => (n === i ? { ...v, name: e.target.value } : v)))}
              />
              <TextField
                select
                label={`Cell ${i + 1} ad set`}
                required
                value={cell.adsetId}
                onChange={(e) => setCells((c) => c.map((v, n) => (n === i ? { ...v, adsetId: e.target.value } : v)))}
              >
                {sets.map((s) => (
                  <MenuItem value={s.id} key={s.id} disabled={cells.some((v, n) => n !== i && v.adsetId === s.id)}>
                    {s.name}
                  </MenuItem>
                ))}
              </TextField>
              <TextField
                label={`Cell ${i + 1} audience percentage`}
                type="number"
                value={cell.percentage}
                onChange={(e) =>
                  setCells((c) => c.map((v, n) => (n === i ? { ...v, percentage: Number(e.target.value) } : v)))
                }
                required
              />
              {cells.length > 2 && (
                <Button onClick={() => setCells((c) => c.filter((_, n) => n !== i))}>Remove cell {i + 1}</Button>
              )}
            </Stack>
          ))}
          <Typography color={cells.reduce((n, c) => n + c.percentage, 0) === 100 ? "text.secondary" : "error"}>
            Audience allocation: {cells.reduce((n, c) => n + c.percentage, 0)}% of 100%
          </Typography>
          <Button
            disabled={cells.length >= 5}
            onClick={() =>
              setCells((c) => [
                ...c,
                { name: `Group ${String.fromCharCode(65 + c.length)}`, adsetId: "", percentage: 0 },
              ])
            }
          >
            Add test cell
          </Button>
          <Button
            type="submit"
            variant="contained"
            disabled={busy || !account.verifiedAt || cells.reduce((n, c) => n + c.percentage, 0) !== 100}
            sx={{ alignSelf: "flex-start" }}
          >
            {editing ? "Save draft changes" : "Save experiment draft"}
          </Button>
          {editing && (
            <Button
              onClick={() => {
                setEditing(undefined);
                setName("");
              }}
            >
              Start a new experiment
            </Button>
          )}
        </Stack>
      </Paper>
      <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center" }}>
        <Typography component="h3" variant="h6">
          Studies
        </Typography>
        <Button
          disabled={busy || !account.verifiedAt}
          onClick={() => void run(() => metaAdsApi.syncExperiments(account.id), "Studies imported from Meta.")}
        >
          Import Meta studies
        </Button>
        <Button disabled={busy} onClick={() => void load()}>
          Refresh studies
        </Button>
      </Stack>
      {!rows.length && (
        <Typography color="text.secondary">
          Your experiment drafts and registered Meta studies will appear here.
        </Typography>
      )}
      {rows.map((o) => (
        <Stack key={o.uuid} spacing={1}>
          <OperationList rows={[o]} />
          <Stack direction="row" spacing={1} sx={{ flexWrap: "wrap" }}>
            {o.state === "DRAFT" && (
              <>
                <Button
                  disabled={busy}
                  onClick={() =>
                    void run(async () => {
                      const s = o.specification;
                      setSets((await metaAdsApi.details(String(s.campaignId))).adsets);
                      setEditing(o.uuid);
                      setName(o.name);
                      setCampaignId(String(s.campaignId));
                      setVariable(String(s.variable));
                      setCells(s.cells as Cell[]);
                      const local = (v: unknown) => {
                        const d = new Date(String(v));
                        return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
                      };
                      setStart(local(s.startAt));
                      setEnd(local(s.endAt));
                      document.getElementById("ads-experiment-form")?.scrollIntoView({ block: "start" });
                    }, "Experiment draft loaded for editing.")
                  }
                >
                  Edit draft
                </Button>
                <Button disabled={busy} onClick={() => setReview(o)}>
                  Review registration
                </Button>
                <Button
                  disabled={busy}
                  color="error"
                  onClick={() => void run(() => metaAdsApi.deleteExperiment(o.uuid), "Experiment draft deleted.")}
                >
                  Delete draft
                </Button>
              </>
            )}
            {o.remote_id && (
              <Button
                disabled={busy}
                onClick={() =>
                  void run(
                    async () => setReport(await metaAdsApi.experimentResults(o.uuid)),
                    "Study report refreshed from Meta.",
                  )
                }
              >
                Load Meta results
              </Button>
            )}
          </Stack>
        </Stack>
      ))}
      <Dialog open={!!review} onClose={() => !busy && setReview(null)} maxWidth="sm" fullWidth>
        <DialogTitle>Register experiment in Meta?</DialogTitle>
        <DialogContent>
          {error && (
            <Alert severity="error" sx={{ mb: 2 }}>
              {error}
            </Alert>
          )}
          <Stack spacing={2} sx={{ pt: 1 }}>
            <Typography sx={{ fontWeight: 700 }}>
              {review?.name} · {account.name}
            </Typography>
            <Typography>Variable: {String(review?.specification.variable ?? "")}</Typography>
            <Typography>
              {String(review?.specification.startAt ?? "")} → {String(review?.specification.endAt ?? "")}
            </Typography>
            {((review?.specification.cells as Cell[]) ?? []).map((c, i) => (
              <Typography key={i}>
                {c.name} · Ad set {c.adsetId} · {c.percentage}%
              </Typography>
            ))}
            <Alert severity="info">
              Meta will reserve mutually exclusive audiences for this study. The campaign must be paused and remains
              paused. Activation uses the existing reviewed campaign action.
            </Alert>
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button disabled={busy} onClick={() => setReview(null)}>
            Cancel
          </Button>
          <Button
            disabled={busy}
            variant="contained"
            onClick={() =>
              review &&
              void run(async () => {
                await metaAdsApi.publishExperiment(review.uuid);
                setReview(null);
              }, "Study registered in Meta. Review campaign budgets and schedule before activation.")
            }
          >
            Register study
          </Button>
        </DialogActions>
      </Dialog>
      <Dialog open={!!report} onClose={() => setReport(null)} maxWidth="md" fullWidth>
        <DialogTitle>{report?.name} · Meta results</DialogTitle>
        <DialogContent>
          <Alert severity="info" sx={{ mb: 2 }}>
            These are Meta’s returned study results. Empty or preliminary results do not establish a winner.
          </Alert>
          <MetaStudyResults result={report?.result ?? null} />
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setReport(null)}>Close</Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
}
