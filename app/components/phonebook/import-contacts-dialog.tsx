import { useRef, useState } from "react";
import Dialog from "@mui/material/Dialog";
import DialogTitle from "@mui/material/DialogTitle";
import DialogContent from "@mui/material/DialogContent";
import DialogActions from "@mui/material/DialogActions";
import TextField from "@mui/material/TextField";
import Button from "@mui/material/Button";
import Alert from "@mui/material/Alert";
import Stack from "@mui/material/Stack";
import Typography from "@mui/material/Typography";
import ToggleButtonGroup from "@mui/material/ToggleButtonGroup";
import ToggleButton from "@mui/material/ToggleButton";
import Select from "@mui/material/Select";
import MenuItem from "@mui/material/MenuItem";
import UploadFileRoundedIcon from "@mui/icons-material/UploadFileRounded";
import DownloadRoundedIcon from "@mui/icons-material/DownloadRounded";
import { apiClient, ApiError } from "~/utils/api-client";
import type { ImportSummary, PhonebookFolder } from "~/data/types";

interface ImportContactsDialogProps {
  open: boolean;
  onClose: () => void;
  folders: PhonebookFolder[];
  defaultFolderId?: string;
  onImported: (result: { folder: PhonebookFolder; summary: ImportSummary }) => void;
}

export function ImportContactsDialog({ open, onClose, folders, defaultFolderId, onImported }: ImportContactsDialogProps) {
  const [target, setTarget] = useState<"new" | "existing">(defaultFolderId ? "existing" : "new");
  const [folderName, setFolderName] = useState("");
  const [folderId, setFolderId] = useState(defaultFolderId ?? "");
  const [file, setFile] = useState<File | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [summary, setSummary] = useState<ImportSummary | null>(null);
  const [preview, setPreview] = useState<{ key: string; file: File; result: ImportSummary } | null>(null);
  const [mapping, setMapping] = useState<Record<string, string>>({});
  const [country, setCountry] = useState("");
  const [nationalLength, setNationalLength] = useState("10");
  const previewKey = JSON.stringify([target, folderId, folderName, mapping, country, nationalLength]);
  const canReview = !!file && (target === "new" ? !!folderName.trim() : !!folderId);
  const fileInputRef = useRef<HTMLInputElement>(null);

  function handleClose() {
    setTarget(defaultFolderId ? "existing" : "new");
    setFolderName("");
    setFolderId(defaultFolderId ?? "");
    setFile(null);
    setError(null);
    setSummary(null);
    setPreview(null);
    setMapping({});
    setCountry("");
    setNationalLength("10");
    onClose();
  }

  async function handleDownloadTemplate() {
    try {
      await apiClient.downloadContactTemplate();
    } catch {
      setError("Failed to download template.");
    }
  }

  function options(source: File) {
    return {
      file: source, folderName: target === "new" ? folderName.trim() : undefined,
      folderId: target === "existing" ? folderId : undefined, mapping,
      countryCode: country.trim().replace(/^\+/, ""), nationalLength,
    };
  }

  function downloadErrors(result: ImportSummary) {
    const quote = (value: string) => {
      const safe = /^[\s]*[=+@-]/.test(value) ? "'" + value : value;
      return '"' + safe.replaceAll('"', '""') + '"';
    };
    const fields = ["name", "channel", "handle", "phone", "email"];
    const rows = result.errors.map(row => [String(row.row), ...fields.map(field => row.values?.[field] ?? ""), row.message]);
    const csv = [["Row", ...fields, "Reason"], ...rows].map(row => row.map(quote).join(",")).join("\r\n");
    const url = URL.createObjectURL(new Blob([csv], { type: "text/csv;charset=utf-8" }));
    const link = document.createElement("a");
    link.href = url;
    link.download = "phonebook-rejected-rows.csv";
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  async function review() {
    if (!file || !canReview) return;
    setSubmitting(true);
    setError(null);
    try {
      setPreview({ key: previewKey, file, result: await apiClient.previewPhonebookImport(options(file)) });
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not preview the import.");
    } finally {
      setSubmitting(false);
    }
  }

  async function handleSubmit() {
    if (!file) return;
    if (target === "new" && !folderName.trim()) return;
    if (target === "existing" && !folderId) return;

    setSubmitting(true);
    setError(null);
    try {
      const result = await apiClient.importContactsToFolder(options(file));
      setSummary(result.summary);
      onImported(result);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Import failed.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Dialog open={open} onClose={submitting ? undefined : handleClose} maxWidth="sm" fullWidth>
      <DialogTitle>Import Contacts</DialogTitle>
      <DialogContent>
        {error && (
          <Alert severity="error" sx={{ mb: 2 }}>
            {error}
          </Alert>
        )}

        {summary ? (
          <Stack spacing={1.5} sx={{ mt: 1 }}>
            <Alert severity="success">
              {summary.created} created, {summary.attached} attached, {summary.skipped} skipped.
            </Alert>
            {summary.errors.length > 0 && (
              <Alert severity="warning">
                <Stack spacing={0.5}>
                  {summary.errors.map((e, idx) => (
                    <Typography key={idx} variant="caption">
                      Row {e.row}: {e.message}
                    </Typography>
                  ))}
                </Stack>
              </Alert>
            )}
          </Stack>
        ) : (
          <Stack spacing={2.5} sx={{ mt: 1 }}>
            <Button
              variant="text"
              size="small"
              startIcon={<DownloadRoundedIcon />}
              onClick={handleDownloadTemplate}
              sx={{ alignSelf: "flex-start" }}
            >
              Download blank template (.xlsx)
            </Button>

            <ToggleButtonGroup
              exclusive
              value={target}
              onChange={(_, value) => value && setTarget(value)}
              size="small"
            >
              <ToggleButton value="new">New folder</ToggleButton>
              <ToggleButton value="existing">Existing folder</ToggleButton>
            </ToggleButtonGroup>

            {target === "new" ? (
              <TextField
                fullWidth
                label="Folder name"
                value={folderName}
                onChange={(e) => setFolderName(e.target.value)}
              />
            ) : (
              <Select
                fullWidth
                displayEmpty
                value={folderId}
                onChange={(e) => setFolderId(e.target.value)}
              >
                <MenuItem value="" disabled>
                  Select a folder
                </MenuItem>
                {folders.map((f) => (
                  <MenuItem key={f.id} value={f.id}>
                    {f.name}
                  </MenuItem>
                ))}
              </Select>
            )}

            <Button
              variant="outlined"
              component="label"
              startIcon={<UploadFileRoundedIcon />}
              sx={{ alignSelf: "flex-start" }}
            >
              {file ? file.name : "Choose CSV or XLSX file"}
              <input
                ref={fileInputRef}
                type="file"
                hidden
                accept=".csv,.txt,.xlsx"
                onChange={(e) => { setFile(e.target.files?.[0] ?? null); setMapping({}); setPreview(null); }}
              />
            </Button>
            <Stack direction={{ xs: "column", sm: "row" }} spacing={1}>
              <TextField label="Default country code (optional)" value={country} onChange={event => setCountry(event.target.value)} placeholder="+91" />
              {country && <TextField label="Local number digits" type="number" value={nationalLength} onChange={event => setNationalLength(event.target.value)} />}
            </Stack>
            {!!preview?.result.headers?.length && <Stack spacing={1}>
              <Typography variant="subtitle2">Map spreadsheet columns</Typography>
              {["name", "channel", "handle", "phone", "email"].map(field => (
                <TextField key={field} select size="small" label={field[0].toUpperCase() + field.slice(1) + " column"}
                  value={mapping[field] ?? ""} onChange={event => setMapping(previous => ({ ...previous, [field]: event.target.value }))}>
                  <MenuItem value="">Match header automatically</MenuItem>
                  {preview.result.headers?.map((heading, index) => <MenuItem value={String(index)} key={index}>
                    {heading || "Column " + (index + 1)}
                  </MenuItem>)}
                </TextField>
              ))}
            </Stack>}
            {preview && (preview.key === previewKey && preview.file === file ? <Alert severity={preview.result.errors.length ? "warning" : "info"}>
              {preview.result.created} new, {preview.result.linked ?? 0} linked, {preview.result.duplicates ?? 0} duplicates, {preview.result.errors.length} rejected.
              {!!preview.result.errors.length && <Button size="small" onClick={() => downloadErrors(preview.result)}>Download rejected rows</Button>}
            </Alert> : <Typography variant="body2">Preview again to apply your changes.</Typography>)}
          </Stack>
        )}
      </DialogContent>
      <DialogActions sx={{ px: 3, pb: 2.5 }}>
        {summary ? (
          <Button variant="contained" onClick={handleClose}>
            Done
          </Button>
        ) : (
          <>
            <Button onClick={handleClose} disabled={submitting}>Cancel</Button>
            <Button onClick={() => void review()} disabled={submitting || !canReview}>Preview</Button>
            <Button
              variant="contained"
              onClick={handleSubmit}
              disabled={
                submitting || !canReview || preview?.key !== previewKey || preview.file !== file || !preview.result.attached
              }
            >
              Import
            </Button>
          </>
        )}
      </DialogActions>
    </Dialog>
  );
}
