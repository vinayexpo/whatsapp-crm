import { Accordion, AccordionDetails, AccordionSummary, Button, Stack, TextField, Typography } from "@mui/material";
import ExpandMoreRounded from "@mui/icons-material/ExpandMoreRounded";
import { type AdAccount, type AdSpec, type AdSetDraft, totalDailyBudget } from "~/utils/meta-ads-api";
import { AdsAdvancedFields } from "./ads-advanced-fields";

export function AdsAdSetsEditor({
  account,
  spec,
  onChange,
}: {
  account: AdAccount;
  spec: AdSpec;
  onChange: (sets: AdSetDraft[]) => void;
}) {
  const sets = spec.additionalAdSets ?? [];
  function change(index: number, patch: Partial<AdSetDraft>) {
    onChange(sets.map((s, i) => (i === index ? { ...s, ...patch } : s)));
  }
  return (
    <Stack spacing={2}>
      <Typography component="h3" variant="h6">
        Ad sets
      </Typography>
      <Typography color="text.secondary">
        The audience and creative above form your first ad set. Add separate audiences, daily budgets and creative
        variants below. All ad sets share the campaign goal and schedule.
      </Typography>
      <Typography sx={{ fontWeight: 700 }}>
        {sets.length + 1} ad sets · Combined daily budget:{" "}
        {new Intl.NumberFormat("en-IN", { style: "currency", currency: account.currency ?? "INR" }).format(
          totalDailyBudget(spec) / 100,
        )}
      </Typography>
      {sets.map((child, i) => (
        <Accordion key={i} disableGutters variant="outlined">
          <AccordionSummary expandIcon={<ExpandMoreRounded />}>
            <Typography>
              {i + 2}. {child.name || "Untitled ad set"}
            </Typography>
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={2}>
              <TextField
                label={`Ad set ${i + 2} name`}
                value={child.name}
                onChange={(e) => change(i, { name: e.target.value })}
              />
              <TextField
                label={`Ad set ${i + 2} daily budget (${account.currency})`}
                type="number"
                value={child.dailyBudget / 100}
                onChange={(e) => change(i, { dailyBudget: Math.round(Number(e.target.value) * 100) })}
              />
              <TextField
                label={`Ad set ${i + 2} countries`}
                value={child.countries.join(",")}
                onChange={(e) =>
                  change(i, {
                    countries: e.target.value
                      .toUpperCase()
                      .split(",")
                      .map((s) => s.trim()),
                  })
                }
                helperText="Two-letter country codes, separated by commas."
              />
              <Stack direction={{ xs: "column", sm: "row" }} spacing={2}>
                <TextField
                  fullWidth
                  label={`Ad set ${i + 2} minimum age`}
                  type="number"
                  value={child.ageMin}
                  onChange={(e) => change(i, { ageMin: Number(e.target.value) })}
                />
                <TextField
                  fullWidth
                  label={`Ad set ${i + 2} maximum age`}
                  type="number"
                  value={child.ageMax}
                  onChange={(e) => change(i, { ageMax: Number(e.target.value) })}
                />
              </Stack>
              <AdsAdvancedFields
                section="audience"
                account={account}
                spec={{ ...spec, ...child }}
                onChange={(patch) => change(i, patch)}
              />
              {spec.destination !== "catalog" && (
                <AdsAdvancedFields
                  section="creative"
                  account={account}
                  spec={{ ...spec, ...child }}
                  onChange={(patch) => change(i, patch)}
                />
              )}
              {spec.destination !== "catalog" && (
                <TextField
                  label={`Ad set ${i + 2} headline`}
                  value={child.headline}
                  onChange={(e) => change(i, { headline: e.target.value })}
                />
              )}
              <TextField
                label={`Ad set ${i + 2} message`}
                multiline
                minRows={3}
                value={child.message}
                onChange={(e) => change(i, { message: e.target.value })}
              />
              {spec.destination !== "catalog" && (
                <TextField
                  label={`Ad set ${i + 2} image URL`}
                  value={child.imageUrl}
                  onChange={(e) => change(i, { imageUrl: e.target.value })}
                />
              )}
              <Button color="error" onClick={() => onChange(sets.filter((_, n) => n !== i))}>
                Remove ad set {i + 2}
              </Button>
            </Stack>
          </AccordionDetails>
        </Accordion>
      ))}
      <Button
        variant="outlined"
        disabled={sets.length >= 9}
        onClick={() => {
          const {
            name,
            dailyBudget,
            countries,
            ageMin,
            ageMax,
            placements,
            positions,
            customAudienceIds,
            excludedAudienceIds,
            headline,
            message,
            imageUrl,
            format,
            videoId,
            cards,
          } = spec;
          onChange([
            ...sets,
            {
              name: `${name} · Variant ${sets.length + 2}`,
              dailyBudget,
              countries,
              ageMin,
              ageMax,
              placements,
              positions,
              customAudienceIds,
              excludedAudienceIds,
              headline,
              message,
              imageUrl,
              format,
              videoId,
              cards,
            },
          ]);
        }}
      >
        Add ad set
      </Button>
    </Stack>
  );
}
