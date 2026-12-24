import { useEffect, useState } from "react";
import { useSearchParams } from "react-router";
import Box from "@mui/material/Box";
import Button from "@mui/material/Button";
import Stack from "@mui/material/Stack";
import Typography from "@mui/material/Typography";
import Paper from "@mui/material/Paper";
import TextField from "@mui/material/TextField";
import InputAdornment from "@mui/material/InputAdornment";
import Select from "@mui/material/Select";
import MenuItem from "@mui/material/MenuItem";
import Table from "@mui/material/Table";
import TableHead from "@mui/material/TableHead";
import TableBody from "@mui/material/TableBody";
import TableRow from "@mui/material/TableRow";
import TableCell from "@mui/material/TableCell";
import TableContainer from "@mui/material/TableContainer";
import TablePagination from "@mui/material/TablePagination";
import Avatar from "@mui/material/Avatar";
import Chip from "@mui/material/Chip";
import SearchRoundedIcon from "@mui/icons-material/SearchRounded";
import { AppLayout } from "~/components/app-layout/app-layout";
import { ChannelIcon } from "~/components/channel-icon/channel-icon";
import { ContactDetailDrawer } from "~/components/contacts/contact-detail-drawer";
import { PIPELINE_STAGES } from "~/data/pipeline-stages";
import { apiRequest } from "~/utils/api-client";
import { useCrmStore } from "~/hooks/use-crm-store";
import { formatCurrency, formatRelativeTime } from "~/utils/format";
import type { ChannelType, PipelineStageId } from "~/data/types";
import type { Route } from "./+types/contacts";

export function meta({}: Route.MetaArgs) {
  return [
    { title: "Contacts — Creative Connects" },
    { name: "description", content: "Search, filter, and manage your complete customer database." },
  ];
}

export default function Contacts() {
  const { contacts, contactsPagination, fetchContactsPage, allContacts } = useCrmStore();
  const [searchParams, setSearchParams] = useSearchParams();
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [channelFilter, setChannelFilter] = useState<ChannelType | "all">("all");
  const [stageFilter, setStageFilter] = useState<PipelineStageId | "all">("all");
  const [fields, setFields] = useState<{ key: string; label: string }[]>([]);
  const [field, setField] = useState("");
  const [fieldValue, setFieldValue] = useState("");
  const [requirement, setRequirement] = useState({ key: "", value: "" });
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(20);

  useEffect(() => {
    let mounted = true;
    apiRequest<{ data: typeof fields }>("/api/v1/sales-workflow/fields")
      .then(result => { if (mounted) setFields(result.data); }).catch(() => {});
    return () => { mounted = false; };
  }, []);

  const selectedContactId = searchParams.get("contactId");
  const selectedContact =
    allContacts.find((c) => c.id === selectedContactId) ?? contacts.find((c) => c.id === selectedContactId) ?? null;

  useEffect(() => {
    const timeout = setTimeout(() => setDebouncedSearch(search.trim()), 300);
    return () => clearTimeout(timeout);
  }, [search]);

  useEffect(() => {
    setPage(0);
  }, [debouncedSearch, channelFilter, stageFilter, requirement]);

  useEffect(() => {
    fetchContactsPage(
      page + 1,
      {
        search: debouncedSearch || undefined,
        channel: channelFilter === "all" ? undefined : channelFilter,
        pipelineStage: stageFilter === "all" ? undefined : stageFilter,
        requirement: requirement.key || undefined,
        requirementValue: requirement.value || undefined,
      },
      rowsPerPage,
    );
  }, [fetchContactsPage, page, rowsPerPage, debouncedSearch, channelFilter, stageFilter, requirement]);

  const pagedContacts = contacts;

  return (
    <AppLayout>
      <Box sx={{ p: { xs: 2, md: 4 }, flex: 1, minWidth: 0, overflowY: "auto" }}>
        <Stack sx={{ mb: 3 }}>
          <Typography variant="h4" sx={{ fontSize: { xs: "1.5rem", md: "1.8rem" } }}>
            Contacts
          </Typography>
          <Typography variant="body2" sx={{ color: "text.secondary", mt: 0.5 }}>
            {contactsPagination.total} customer profiles across WhatsApp and Instagram
          </Typography>
        </Stack>

        <Stack direction={{ xs: "column", sm: "row" }} spacing={1.5} sx={{ mb: 2.5 }}>
          <TextField
            placeholder="Search by name, handle, or tag…"
            size="small"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            sx={{ flex: 1, maxWidth: { sm: 340 } }}
            slotProps={{
              input: {
                startAdornment: (
                  <InputAdornment position="start">
                    <SearchRoundedIcon fontSize="small" />
                  </InputAdornment>
                ),
              },
            }}
          />
          <Select size="small" value={channelFilter} onChange={(e) => setChannelFilter(e.target.value as ChannelType | "all")} sx={{ minWidth: 160 }}>
            <MenuItem value="all">All channels</MenuItem>
            <MenuItem value="whatsapp">WhatsApp</MenuItem>
            <MenuItem value="instagram">Instagram</MenuItem>
            <MenuItem value="website">Website</MenuItem>
          </Select>
          <Select size="small" value={stageFilter} onChange={(e) => setStageFilter(e.target.value as PipelineStageId | "all")} sx={{ minWidth: 160 }}>
            <MenuItem value="all">All stages</MenuItem>
            {PIPELINE_STAGES.map((stage) => (
              <MenuItem key={stage.id} value={stage.id}>
                {stage.name}
              </MenuItem>
            ))}
          </Select>
        </Stack>

        {!!fields.length && <Stack component="form" onSubmit={event => { event.preventDefault(); setRequirement({ key: field, value: fieldValue.trim() }); }}
          direction={{ xs: "column", sm: "row" }} sx={{ gap: 1, mb: 2 }}>
          <TextField select label="Sales field" size="small" value={field} onChange={event => setField(event.target.value)} sx={{ minWidth: 155 }}>
            <MenuItem value="">Select a sales field</MenuItem>
            {fields.map(item => <MenuItem key={item.key} value={item.key}>{item.label}</MenuItem>)}
          </TextField>
          <TextField size="small" label="Exact answer" value={fieldValue} onChange={event => setFieldValue(event.target.value.slice(0, 220))} />
          <Button variant="outlined" type="submit" disabled={!field || !fieldValue.trim()}>Apply filter</Button>
          {requirement.key && <Button onClick={() => { setField(""); setFieldValue(""); setRequirement({ key: "", value: "" }); }}>Clear filter</Button>}
        </Stack>}
        <Paper variant="outlined" sx={{ borderRadius: 3, overflow: "hidden" }}>
          <TableContainer>
            <Table>
              <TableHead>
                <TableRow>
                  <TableCell>Contact</TableCell>
                  <TableCell>Channel</TableCell>
                  <TableCell>Tags</TableCell>
                  <TableCell>Stage</TableCell>
                  <TableCell align="right">Deal Value</TableCell>
                  <TableCell align="right">Last Interaction</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {pagedContacts.map((contact) => {
                  const stage = PIPELINE_STAGES.find((s) => s.id === contact.pipelineStage);
                  return (
                    <TableRow
                      key={contact.id}
                      hover
                      sx={{ cursor: "pointer" }}
                      onClick={() => setSearchParams({ contactId: contact.id })}
                    >
                      <TableCell>
                        <Stack direction="row" sx={{ alignItems: "center", gap: 1.5 }}>
                          <Avatar src={contact.avatarUrl} alt={contact.name} sx={{ width: 36, height: 36 }} />
                          <Box>
                            <Typography variant="body2" sx={{ fontWeight: 700 }}>
                              {contact.name}
                            </Typography>
                            <Typography variant="caption" sx={{ color: "text.secondary" }}>
                              {contact.handle}
                            </Typography>
                          </Box>
                        </Stack>
                      </TableCell>
                      <TableCell>
                        <ChannelIcon channel={contact.channel} size={22} />
                      </TableCell>
                      <TableCell>
                        <Stack direction="row" sx={{ gap: 0.5, flexWrap: "wrap", maxWidth: 220 }}>
                          {contact.tags.map((tag) => (
                            <Chip key={tag} label={tag} size="small" />
                          ))}
                        </Stack>
                      </TableCell>
                      <TableCell>
                        {stage && (
                          <Chip
                            label={stage.name}
                            size="small"
                            sx={{ bgcolor: `${stage.color}22`, color: stage.color, fontWeight: 700 }}
                          />
                        )}
                      </TableCell>
                      <TableCell align="right">
                        <Typography variant="body2" sx={{ fontWeight: 600 }}>
                          {formatCurrency(contact.dealValue)}
                        </Typography>
                      </TableCell>
                      <TableCell align="right">
                        <Typography variant="caption" sx={{ color: "text.secondary" }}>
                          {formatRelativeTime(contact.lastInteractionAt)}
                        </Typography>
                      </TableCell>
                    </TableRow>
                  );
                })}
                {pagedContacts.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={6} sx={{ textAlign: "center", py: 4 }}>
                      <Typography variant="body2" sx={{ color: "text.secondary" }}>
                        No contacts match your filters.
                      </Typography>
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </TableContainer>
          <TablePagination
            component="div"
            count={contactsPagination.total}
            page={page}
            onPageChange={(_, newPage) => setPage(newPage)}
            rowsPerPage={rowsPerPage}
            onRowsPerPageChange={(e) => {
              setRowsPerPage(parseInt(e.target.value, 10));
              setPage(0);
            }}
            rowsPerPageOptions={[10, 20, 50, 100]}
          />
        </Paper>
      </Box>

      <ContactDetailDrawer contact={selectedContact} onClose={() => setSearchParams({})} />
    </AppLayout>
  );
}
