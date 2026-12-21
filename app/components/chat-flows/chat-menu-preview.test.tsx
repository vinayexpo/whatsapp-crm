import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it } from "vitest";
import type { ChatMenuFlow } from "~/data/types";
import { ChatMenuPreview } from "./chat-menu-preview";

afterEach(cleanup);

it("opens a list, follows a sample rule branch, and restarts", () => {
  const flow: ChatMenuFlow = {
    id: "menu", name: "Support", channel: "whatsapp", status: "paused", triggerKeyword: "start",
    entryNodeId: "start", createdAt: "", nodes: [
      { id: "start", type: "menu", message: "How can we help?", renderAs: "list", listButtonLabel: "Choose a topic",
        buttons: [{ id: "support", label: "Order support", nextNodeId: "condition" }] },
      { id: "condition", type: "condition", message: "", condition: { field: "tag", value: "Customer" },
        buttons: [{ id: "yes", label: "Yes", nextNodeId: "end" }, { id: "no", label: "No", nextNodeId: "missing" }] },
      { id: "end", type: "content", message: "We can help with your order.", buttons: [] },
    ],
  };
  render(<ChatMenuPreview flow={flow} />);
  expect(screen.queryByRole("button", { name: "Order support" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Choose a topic" }));
  fireEvent.click(screen.getByRole("button", { name: "Order support" }));
  fireEvent.click(screen.getByRole("button", { name: /^Does not match$/ }));
  expect(screen.getByRole("alert").textContent).toContain("This step is missing");
  fireEvent.click(screen.getByRole("button", { name: "Back one step" }));
  fireEvent.click(screen.getByRole("button", { name: /^Matches$/ }));
  expect(screen.getByText("We can help with your order.")).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "Restart preview" }));
  expect(screen.getByRole("button", { name: "Choose a topic" })).toBeTruthy();
  expect(screen.queryByText("We can help with your order.")).toBeNull();
});
