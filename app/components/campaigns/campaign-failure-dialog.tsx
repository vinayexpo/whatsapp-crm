import { useEffect, useState } from "react";
import Dialog from "@mui/material/Dialog";
import DialogTitle from "@mui/material/DialogTitle";
import DialogContent from "@mui/material/DialogContent";
import List from "@mui/material/List";
import ListItem from "@mui/material/ListItem";
import ListItemText from "@mui/material/ListItemText";
import Typography from "@mui/material/Typography";
import CircularProgress from "@mui/material/CircularProgress";
import Box from "@mui/material/Box";
import Alert from "@mui/material/Alert";
import Button from "@mui/material/Button";
import DialogActions from "@mui/material/DialogActions";
import { apiClient } from "~/utils/api-client";
import type { CampaignRecipient } from "~/data/types";

export function CampaignFailureDialog({
  campaignId,
  campaignName,
  open,
  onClose,
}: {
  campaignId: string | null;
  campaignName: string;
  open: boolean;
  onClose: () => void;
}) {
  const [recipients, setRecipients] = useState<CampaignRecipient[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [revision, setRevision] = useState(0);

  useEffect(() => {
    if (!open || !campaignId) return;
    let current = true;
    setLoading(true);
    setRecipients([]);
    setError("");
    apiClient
      .listCampaignRecipients(campaignId)
      .then((data) => {
        if (current) setRecipients(data.filter((r) => r.status === "failed"));
      })
      .catch((e) => {
        if (current) setError(e instanceof Error ? e.message : "Could not load failure details. Try again.");
      })
      .finally(() => {
        if (current) setLoading(false);
      });
    return () => {
      current = false;
    };
  }, [open, campaignId, revision]);

  return (
    <Dialog open={open} onClose={onClose} maxWidth="sm" fullWidth aria-labelledby="campaign-failure-title">
      <DialogTitle id="campaign-failure-title">Failed recipients — {campaignName}</DialogTitle>
      <DialogContent sx={{ overflowWrap: "anywhere" }}>
        {loading ? (
          <Box sx={{ display: "flex", justifyContent: "center", py: 4 }}>
            <CircularProgress size={24} />
          </Box>
        ) : error ? (
          <Alert severity="error" action={<Button onClick={() => setRevision((r) => r + 1)}>Retry</Button>}>
            {error}
          </Alert>
        ) : recipients.length === 0 ? (
          <Typography variant="body2" sx={{ color: "text.secondary", py: 2 }}>
            No failed recipients found.
          </Typography>
        ) : (
          <List dense>
            {recipients.map((recipient) => (
              <ListItem key={recipient.id} divider>
                <ListItemText
                  primary={recipient.contactName || recipient.contactHandle || "Unknown contact"}
                  secondary={
                    <>
                      <Typography component="span" variant="body2" sx={{ display: "block" }}>
                        {recipient.contactName && recipient.contactHandle}
                      </Typography>
                      {recipient.failureReason?.trim() || "The provider did not supply a failure reason."}
                    </>
                  }
                />
              </ListItem>
            ))}
          </List>
        )}
      </DialogContent>
      <DialogActions>
        <Button disabled={loading} onClick={() => setRevision((r) => r + 1)}>
          Refresh details
        </Button>
        <Button onClick={onClose}>Close</Button>
      </DialogActions>
    </Dialog>
  );
}
