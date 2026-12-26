import { useEffect, useMemo, useState } from "react";
import { Alert, Autocomplete, Box, Button, Checkbox, Chip, LinearProgress, MenuItem, Paper, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Typography, useTheme } from "@mui/material";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import dayjs from "dayjs";
import { apiRequest } from "~/utils/api-client";
import { PaginatedListFooter } from "~/components/common/paginated-list-footer";
import { CampaignWorkspaceDetail } from "./campaign-workspace-detail";
import { campaignMetrics, campaignRate, campaignSenderLabel, type WorkspaceCampaign, type WorkspaceCampaignData } from "./campaign-workspace-types";

const dateLabel = (value: string) => dayjs(value).format("MMM D, YYYY");
const series = [
  { key: "delivered", label: "Delivered" },
  { key: "replied", label: "Replies" },
  { key: "failed", label: "Failures" },
] as const;
type Series = typeof series[number]["key"];
type Filters = { from: string; to: string; channel: string; sender: string; campaign: string };
type OpenDetail = { campaign: WorkspaceCampaign; status: string };

export function CampaignWorkspace({ revision }: { revision: number }) {
  const theme = useTheme();
  const [filters, setFilters] = useState<Filters>(() => ({
    from: dayjs().subtract(29, "day").format("YYYY-MM-DD"), to: dayjs().format("YYYY-MM-DD"), channel: "", sender: "", campaign: "",
  }));
  const [day, setDay] = useState("");
  const [campaignInput, setCampaignInput] = useState("");
  const [campaignSearch, setCampaignSearch] = useState("");
  const [loadedScope, setLoadedScope] = useState("");
  useEffect(() => {
    const timer = setTimeout(() => setCampaignSearch(campaignInput.trim()), 300);
    return () => clearTimeout(timer);
  }, [campaignInput]);
  const [page, setPage] = useState(1);
  const [metric, setMetric] = useState<Series>("delivered");
  const [refresh, setRefresh] = useState(0);
  const [data, setData] = useState<WorkspaceCampaignData>();
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState("");
  const [detail, setDetail] = useState<OpenDetail>();
  const [comparison, setComparison] = useState<WorkspaceCampaign[]>([]);
  const dateValid = Boolean(filters.from && filters.to && filters.from <= filters.to);
  const { from, to, channel, sender, campaign } = filters;
  const scope = JSON.stringify(filters);
  const compareIds = comparison.map(item => item.id).join(",");

  useEffect(() => {
    if (!dateValid) {
      setBusy(false);
      return;
    }
    const controller = new AbortController();
    const query = new URLSearchParams({ from, to, page: String(page) });
    Object.entries({ channel, sender, campaign, day }).forEach(([key, value]) => { if (value) query.set(key, value); });
    if (campaignSearch) query.set("campaignSearch", campaignSearch);
    compareIds.split(",").filter(Boolean).forEach(id => query.append("compare[]", id));
    setBusy(true);
    setError("");
    apiRequest<{ data: WorkspaceCampaignData }>("/api/v1/campaigns/workspace?" + query, { signal: controller.signal })
      .then(({ data: result }) => {
        if (controller.signal.aborted) return;
        if (page > result.meta.lastPage) {
          setPage(result.meta.lastPage);
          return;
        }
        setData(result);
        setLoadedScope(scope);
      })
      .catch((failure: unknown) => {
        if (!controller.signal.aborted) setError(failure instanceof Error ? failure.message : "Could not load the campaign dashboard.");
      })
      .finally(() => { if (!controller.signal.aborted) setBusy(false); });
    return () => controller.abort();
  }, [from, to, channel, sender, campaign, day, page, refresh, revision, dateValid, scope, compareIds, campaignSearch]);

  function changeFilter(key: keyof Filters, value: string) {
    if (filters[key] === value) return;
    setFilters(previous => ({ ...previous, ...(key === "campaign" ? {} : { campaign: "" }), [key]: value }));
    if (key !== "campaign") {
      setCampaignInput("");
      setCampaignSearch("");
    }
    setBusy(true);
    setPage(1);
    setDay("");
    setComparison([]);
  }

  function selectDay(date: string) {
    if (date === day) return;
    setBusy(true);
    setDay(date);
    setPage(1);
  }

  function toggleCompare(row: WorkspaceCampaign) {
    setComparison(previous => previous.some(item => item.id === row.id)
      ? previous.filter(item => item.id !== row.id)
      : previous.length < 2 ? [...previous, row] : previous);
  }

  const seriesLabel = series.find(item => item.key === metric)?.label;
  const chart = useMemo(() => (data?.trend ?? []).map(point => ({ ...point, shortDate: dayjs(point.date).format("MMM D") })), [data?.trend]);
  const currentRows = busy ? [] : data?.campaigns ?? [];

  return (
    <Stack spacing={2.5} aria-label="Campaign dashboard">
      <Paper variant="outlined" sx={{ p: { xs: 2, md: 2.5 } }}>
        <Stack spacing={1.5}>
          <Box sx={{ display: "grid", gap: 1.5, gridTemplateColumns: { xs: "minmax(0, 1fr)", sm: "repeat(2, minmax(0, 1fr))", lg: "repeat(5, minmax(0, 1fr))" } }}>
            <TextField size="small" type="date" label="From" value={from} onChange={event => changeFilter("from", event.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
            <TextField size="small" type="date" label="To" value={to} onChange={event => changeFilter("to", event.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
            <TextField select size="small" label="Channel" value={channel} onChange={event => changeFilter("channel", event.target.value)}>
              <MenuItem value="">All channels</MenuItem><MenuItem value="whatsapp">WhatsApp</MenuItem>
              <MenuItem value="instagram">Instagram</MenuItem><MenuItem value="both">Both</MenuItem>
            </TextField>
            <TextField select size="small" label="Sending account" value={sender} onChange={event => changeFilter("sender", event.target.value)}>
              <MenuItem value="">All senders</MenuItem>
              {data?.senders.map(item => <MenuItem key={item.id} value={item.id}>{campaignSenderLabel(item)}</MenuItem>)}
            </TextField>
            <Autocomplete size="small" options={data?.choices ?? []} filterOptions={options => options}
              value={data?.choices.find(item => item.id === campaign) ?? null}
              getOptionKey={item => item.id} getOptionLabel={item => item.name} isOptionEqualToValue={(a, b) => a.id === b.id}
              onInputChange={(_, value, reason) => { if (reason === "input" || reason === "clear") setCampaignInput(value); }}
              onChange={(_, item) => {
                setCampaignInput("");
                changeFilter("campaign", item?.id ?? "");
              }}
              renderInput={props => <TextField {...props} label="Campaign" placeholder="All campaigns" />} />
          </Box>
          <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center", flexWrap: "wrap", gap: 1 }}>
            <Typography variant="caption" color="text.secondary">
              Dates group broadcasts by when they were created. Each shows its latest available results.
              {Boolean(sender) && " This view includes campaigns configured for or recorded against the selected sender. Totals include the full campaign."}
            </Typography>
            <Button size="small" disabled={busy || !dateValid} onClick={() => setRefresh(value => value + 1)}>Refresh</Button>
          </Stack>
          {!dateValid && <Alert severity="warning">Choose a valid start and end date.</Alert>}
          {error && <Alert severity="error">{error}</Alert>}
          {busy && <LinearProgress aria-label="Loading campaign data" />}
        </Stack>
      </Paper>

      {dateValid && data && scope === loadedScope && !error && <>
        <Box sx={{ display: "grid", gridTemplateColumns: { xs: "repeat(2, minmax(0, 1fr))", md: "repeat(3, minmax(0, 1fr))", xl: "repeat(6, minmax(0, 1fr))" }, gap: 1.5 }}>
          {campaignMetrics.map(item => (
            <Paper variant="outlined" key={item.key} sx={{ p: 2, minWidth: 0 }}>
              <Typography variant="body2" color="text.secondary">{item.label}</Typography>
              <Typography variant="h5" sx={{ mt: 0.75, fontVariantNumeric: "tabular-nums" }}>{data.totals[item.key].toLocaleString()}</Typography>
              <Typography variant="caption" color="text.secondary">
                {"base" in item ? campaignRate(data.totals[item.key], data.totals[item.base]) + " " + item.rate : data.totals.campaigns + " campaigns"}
              </Typography>
            </Paper>
          ))}
        </Box>
        <Paper variant="outlined" sx={{ p: 2, minWidth: 0 }}>
          <Stack direction={{ xs: "column", sm: "row" }} sx={{ justifyContent: "space-between", gap: 1.5, mb: 1 }}>
            <Box>
              <Typography variant="h6">Campaign results over time</Typography>
              <Typography variant="body2" color="text.secondary">Select a bar or date to see campaigns created that day.</Typography>
            </Box>
            <Stack direction="row" sx={{ flexWrap: "wrap", gap: 1 }}>
              <TextField select size="small" label="Chart metric" value={metric} onChange={event => setMetric(event.target.value as Series)} sx={{ minWidth: 116 }}>
                {series.map(item => <MenuItem key={item.key} value={item.key}>{item.label}</MenuItem>)}
              </TextField>
              <TextField select size="small" label="Drill into date" value={day} onChange={event => selectDay(event.target.value)} sx={{ minWidth: 144 }}>
                <MenuItem value="">All dates</MenuItem>
                {chart.map(item => <MenuItem key={item.date} value={item.date}>{dateLabel(item.date)}</MenuItem>)}
              </TextField>
            </Stack>
          </Stack>
          {chart.length ? <Box sx={{ height: { xs: 210, sm: 278 }, minWidth: 0 }}>
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={chart} margin={{ top: 10, right: 6, left: -14, bottom: 0 }}>
                <CartesianGrid vertical={false} stroke={theme.palette.divider} />
                <XAxis dataKey="shortDate" tick={{ fontSize: 11, fill: theme.palette.text.secondary }} />
                <YAxis allowDecimals={false} tick={{ fontSize: 11, fill: theme.palette.text.secondary }} />
                <Tooltip cursor={{ fill: theme.palette.action.hover }} />
                <Bar dataKey={metric} name={seriesLabel} fill={metric === "failed" ? theme.palette.error.main : theme.palette.primary.main}
                  shapeRendering="geometricPrecision" radius={[4, 4, 0, 0]} isAnimationActive={false}
                  onClick={payload => { if (payload.payload?.date) selectDay(payload.payload.date); }} style={{ cursor: "pointer" }} />
              </BarChart>
            </ResponsiveContainer>
          </Box> : <Typography color="text.secondary" sx={{ py: 3 }}>No campaigns in this date range.</Typography>}
        </Paper>

        {!!comparison.length && (
          <Paper variant="outlined" sx={{ p: 2, minWidth: 0 }}>
            <Stack direction="row" sx={{ justifyContent: "space-between", gap: 1, flexWrap: "wrap" }}>
              <Typography variant="h6">Compare campaigns</Typography>
              <Button onClick={() => setComparison([])} size="small">Clear comparison</Button>
            </Stack>
            {comparison.length === 1 ? <Typography color="text.secondary">Select one more campaign to compare with {comparison[0].name}.</Typography> :
              <TableContainer>
                <Table size="small" aria-label="Campaign comparison">
                  <TableHead><TableRow><TableCell>Metric</TableCell>{comparison.map(row => <TableCell key={row.id}>{row.name}</TableCell>)}</TableRow></TableHead>
                  <TableBody>{campaignMetrics.map(item => <TableRow key={item.key}>
                    <TableCell>{item.label}</TableCell>
                    {comparison.map(row => {
                      const counts = data.compared?.find(match => match.id === row.id)?.counts ?? row.counts;
                      return <TableCell key={row.id}>{counts[item.key].toLocaleString()}
                        {"base" in item && <Typography variant="caption" color="text.secondary" sx={{ display: "block" }}>
                          {campaignRate(counts[item.key], counts[item.base])} {item.rate}
                        </Typography>}
                      </TableCell>;
                    })}
                  </TableRow>)}</TableBody>
                </Table>
              </TableContainer>}
          </Paper>
        )}

        <Paper variant="outlined" sx={{ minWidth: 0 }}>
          <Stack direction="row" sx={{ justifyContent: "space-between", alignItems: "center", p: 2, gap: 1, flexWrap: "wrap" }}>
            <Box>
              <Typography variant="h6">Campaign performance</Typography>
              <Typography variant="body2" color="text.secondary">Select up to two campaigns to compare.</Typography>
            </Box>
            {day && <Chip label={dateLabel(day)} onDelete={() => selectDay("")} size="small" />}
          </Stack>
          <TableContainer>
            <Table size="small" aria-label="Campaign results" sx={{ minWidth: 710 }}>
              <TableHead><TableRow><TableCell>Compare</TableCell><TableCell>Campaign</TableCell>
                {campaignMetrics.map(item => <TableCell align="right" key={item.key}>{item.label}</TableCell>)}
              </TableRow></TableHead>
              <TableBody>{currentRows.map(row => {
                const checked = comparison.some(item => item.id === row.id);
                return <TableRow key={row.id} hover>
                  <TableCell><Checkbox size="small" checked={checked} disabled={!checked && comparison.length === 2}
                    onChange={() => toggleCompare(row)} slotProps={{ input: { "aria-label": "Compare " + row.name } }} /></TableCell>
                  <TableCell>
                    <Button size="small" onClick={() => setDetail({ campaign: row, status: "" })} sx={{ px: 0, justifyContent: "flex-start", textAlign: "left" }}>{row.name}</Button>
                    <Typography variant="caption" color="text.secondary" sx={{ display: "block", textTransform: "capitalize" }}>
                      {row.channel} / {row.status}{row.createdAt && " / " + dateLabel(row.createdAt)}
                    </Typography>
                  </TableCell>
                  {campaignMetrics.map(item => <TableCell key={item.key} align="right">
                    {item.key === "failed" && row.counts.failed > 0
                      ? <Button size="small" color="error" aria-label={"Failed recipients for " + row.name} onClick={() => setDetail({ campaign: row, status: "failed" })}>{row.counts.failed.toLocaleString()}</Button>
                      : row.counts[item.key].toLocaleString()}
                  </TableCell>)}
                </TableRow>;
              })}
              {!busy && !currentRows.length && <TableRow><TableCell colSpan={8}>No campaigns match these filters.</TableCell></TableRow>}
              </TableBody>
            </Table>
          </TableContainer>
          <PaginatedListFooter page={page} lastPage={data.meta.lastPage} onPageChange={value => { setBusy(true); setPage(value); }} />
        </Paper>
        {detail && <CampaignWorkspaceDetail key={detail.campaign.id + detail.status} campaign={detail.campaign} initialStatus={detail.status}
          canManage={data.canManage} canRecover={data.canRecover} onClose={() => setDetail(undefined)} />}
      </>}
    </Stack>
  );
}
