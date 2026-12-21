import { useEffect, useState, type FormEvent } from "react";
import Alert from "@mui/material/Alert";
import Dialog from "@mui/material/Dialog";
import DialogActions from "@mui/material/DialogActions";
import DialogContent from "@mui/material/DialogContent";
import DialogTitle from "@mui/material/DialogTitle";
import TextField from "@mui/material/TextField";
import PersonAddRoundedIcon from "@mui/icons-material/PersonAddRounded";
import Box from "@mui/material/Box";
import Drawer from "@mui/material/Drawer";
import Stack from "@mui/material/Stack";
import Typography from "@mui/material/Typography";
import IconButton from "@mui/material/IconButton";
import Button from "@mui/material/Button";
import Menu from "@mui/material/Menu";
import MenuItem from "@mui/material/MenuItem";
import Divider from "@mui/material/Divider";
import List from "@mui/material/List";
import ListItem from "@mui/material/ListItem";
import ListItemAvatar from "@mui/material/ListItemAvatar";
import ListItemText from "@mui/material/ListItemText";
import Avatar from "@mui/material/Avatar";
import CloseRoundedIcon from "@mui/icons-material/CloseRounded";
import DeleteRoundedIcon from "@mui/icons-material/DeleteRounded";
import DownloadRoundedIcon from "@mui/icons-material/DownloadRounded";
import UploadFileRoundedIcon from "@mui/icons-material/UploadFileRounded";
import { ChannelIcon } from "~/components/channel-icon/channel-icon";
import { PaginatedListFooter } from "~/components/common/paginated-list-footer";
import { apiClient } from "~/utils/api-client";
import type { Contact, PhonebookFolder } from "~/data/types";

interface FolderDetailDrawerProps {
  folder: PhonebookFolder | null;
  onClose: () => void;
  onImport: () => void;
  onContactAdded: (folder: PhonebookFolder) => void;
  onRemoveContact: (folderId: string, contactId: string) => void;
  onDeleteFolder: (folderId: string) => void;
}

export function FolderDetailDrawer({ folder, onClose, onImport, onContactAdded, onRemoveContact, onDeleteFolder }: FolderDetailDrawerProps) {
  const [exportMenuAnchor, setExportMenuAnchor] = useState<HTMLElement | null>(null);
  const [contacts, setContacts] = useState<Contact[]>([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [addOpen, setAddOpen] = useState(false);
  const [contactForm, setContactForm] = useState({ name: "", phone: "", email: "" });
  const [addError, setAddError] = useState("");
  const [saving, setSaving] = useState(false);

  function openAddContact() {
    setContactForm({ name: "", phone: "", email: "" });
    setAddError("");
    setAddOpen(true);
  }

  async function addContact(event: FormEvent) {
    event.preventDefault();
    if (!folder || saving) return;
    setSaving(true);
    setAddError("");
    try {
      const updated = await apiClient.addManualPhonebookContact(folder.id, {
        name: contactForm.name.trim(),
        phone: contactForm.phone.trim(),
        email: contactForm.email.trim() || undefined,
      });
      setPage(1);
      onContactAdded(updated);
      setAddOpen(false);
    } catch (error) {
      setAddError(error instanceof Error ? error.message : "Unable to add the contact.");
    } finally {
      setSaving(false);
    }
  }

  useEffect(() => {
    setPage(1);
  }, [folder?.id]);

  useEffect(() => {
    if (!folder) {
      setContacts([]);
      setLastPage(1);
      return;
    }
    let current = true;
    apiClient
      .getPhonebookFolderContacts(folder.id, { page })
      .then(({ data, meta }) => {
        if (!current) return;
        setContacts(data);
        setLastPage(meta.lastPage);
      })
      .catch(() => {
        if (current) setContacts([]);
      });
    return () => { current = false; };
  }, [folder, page]);

  async function handleExport(format: "csv" | "xlsx") {
    if (!folder) return;
    setExportMenuAnchor(null);
    await apiClient.exportPhonebookFolder(folder.id, format, folder.name.replace(/\s+/g, "-").toLowerCase());
  }

  return (
    <Drawer anchor="right" open={Boolean(folder)} onClose={onClose}>
      {folder && (
        <Box sx={{ width: { xs: "min(100vw, 360px)", sm: 440 }, p: 3, height: "100%", overflowY: "auto" }}>
          <Stack direction="row" sx={{ justifyContent: "flex-end" }}>
            <IconButton onClick={onClose} size="small">
              <CloseRoundedIcon fontSize="small" />
            </IconButton>
          </Stack>

          <Stack sx={{ mb: 2 }}>
            <Typography variant="h6">{folder.name}</Typography>
            <Typography variant="body2" sx={{ color: "text.secondary" }}>
              {folder.contactCount} contact{folder.contactCount === 1 ? "" : "s"}
            </Typography>
          </Stack>

          <Stack direction="row" sx={{ mb: 3, flexWrap: "wrap", gap: 1 }}>
            <Button size="small" variant="contained" startIcon={<PersonAddRoundedIcon />} onClick={openAddContact}>
              Add contact
            </Button>
            <Button size="small" variant="outlined" startIcon={<UploadFileRoundedIcon />} onClick={onImport}>
              Import
            </Button>
            <Button
              size="small"
              variant="outlined"
              startIcon={<DownloadRoundedIcon />}
              onClick={(e) => setExportMenuAnchor(e.currentTarget)}
            >
              Export
            </Button>
            <Menu anchorEl={exportMenuAnchor} open={Boolean(exportMenuAnchor)} onClose={() => setExportMenuAnchor(null)}>
              <MenuItem onClick={() => handleExport("xlsx")}>Export as XLSX</MenuItem>
              <MenuItem onClick={() => handleExport("csv")}>Export as CSV</MenuItem>
            </Menu>
            <Button
              size="small"
              variant="outlined"
              color="error"
              startIcon={<DeleteRoundedIcon />}
              onClick={() => onDeleteFolder(folder.id)}
            >
              Delete
            </Button>
          </Stack>

          <Dialog open={addOpen} onClose={() => !saving && setAddOpen(false)} fullWidth maxWidth="xs">
            <Box component="form" onSubmit={addContact}>
              <DialogTitle>Add WhatsApp contact</DialogTitle>
              <DialogContent>
                <Stack spacing={2} sx={{ pt: 1 }}>
                  {addError && <Alert severity="error">{addError}</Alert>}
                  <Typography variant="body2" color="text.secondary">
                    If the number already exists in your workspace, the current contact is added to this folder.
                  </Typography>
                  <TextField autoFocus required label="Name" value={contactForm.name}
                    onChange={(event) => setContactForm({ ...contactForm, name: event.target.value })} />
                  <TextField required type="tel" label="WhatsApp number" value={contactForm.phone}
                    helperText="Include the country code, for example +91 98765 43210."
                    onChange={(event) => setContactForm({ ...contactForm, phone: event.target.value })} />
                  <TextField type="email" label="Email (optional)" value={contactForm.email}
                    onChange={(event) => setContactForm({ ...contactForm, email: event.target.value })} />
                </Stack>
              </DialogContent>
              <DialogActions>
                <Button disabled={saving} onClick={() => setAddOpen(false)}>Cancel</Button>
                <Button type="submit" variant="contained" disabled={saving || !contactForm.name.trim() || !contactForm.phone.trim()}>
                  {saving ? "Adding…" : "Add contact"}
                </Button>
              </DialogActions>
            </Box>
          </Dialog>

          <Divider sx={{ mb: 1 }} />

          <List dense>
            {contacts.map((contact) => (
              <ListItem
                key={contact.id}
                secondaryAction={
                  <IconButton edge="end" size="small" onClick={() => onRemoveContact(folder.id, contact.id)}>
                    <CloseRoundedIcon fontSize="small" />
                  </IconButton>
                }
              >
                <ListItemAvatar>
                  <Avatar src={contact.avatarUrl} alt={contact.name} sx={{ width: 32, height: 32 }} />
                </ListItemAvatar>
                <ListItemText
                  primary={
                    <Stack direction="row" sx={{ alignItems: "center", gap: 0.75 }}>
                      <Typography variant="body2" sx={{ fontWeight: 600 }}>
                        {contact.name}
                      </Typography>
                      <ChannelIcon channel={contact.channel} size={14} />
                    </Stack>
                  }
                  secondary={contact.handle}
                />
              </ListItem>
            ))}
            {contacts.length === 0 && (
              <Typography variant="body2" sx={{ color: "text.secondary", textAlign: "center", py: 3 }}>
                No contacts in this folder yet.
              </Typography>
            )}
          </List>

          <PaginatedListFooter page={page} lastPage={lastPage} onPageChange={setPage} />
        </Box>
      )}
    </Drawer>
  );
}
