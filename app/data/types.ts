export interface PaginationMeta {
  currentPage: number;
  lastPage: number;
  perPage: number;
  total: number;
}

export interface PaginatedResponse<T> {
  data: T[];
  meta: PaginationMeta;
}

export type ChannelType = "whatsapp" | "instagram" | "website" | "voice" | "whatsapp_call";

export type PipelineStageId = "new-lead" | "contacted" | "qualified" | "negotiation" | "won" | "lost";

export interface PipelineStage {
  id: PipelineStageId;
  name: string;
  color: string;
}

export interface Contact {
  id: string;
  name: string;
  avatarUrl: string;
  channel: ChannelType;
  handle: string;
  phone?: string;
  email?: string;
  location?: string;
  tags: string[];
  pipelineStage: PipelineStageId;
  dealValue: number;
  lastInteractionAt: string;
  createdAt: string;
  updatedAt: string;
  notes: string[];
  purchases: { id: string; item: string; amount: number; date: string }[];
}

export type MessageDirection = "inbound" | "outbound";

export type MessageStatus = "pending" | "sent" | "delivered" | "read" | "failed";

export interface Message {
  replyRouting?: { name: string; reason: string } | null;
  id: string;
  conversationId: string;
  direction: MessageDirection;
  text: string;
  timestamp: string;
  status: MessageStatus;
  attachmentUrl?: string;
  attachmentType?: "image" | "document" | "audio" | "video";
  attachmentName?: string;
}

export type ConversationStatus = "open" | "pending" | "resolved" | "archived";

export interface ConversationAssignee {
  id: string;
  name: string;
  avatarUrl: string;
}

export interface ConversationContact {
  id: string;
  name: string;
  avatarUrl: string;
  channel: ChannelType;
}

export interface Conversation {
  agentPaused?: boolean;
  id: string;
  contactId: string;
  contact?: ConversationContact | null;
  channel: ChannelType;
  status: ConversationStatus;
  unreadCount: number;
  lastMessagePreview: string;
  lastMessageAt: string;
  assignedTo: ConversationAssignee | null;
}

export type CampaignStatus = "draft" | "scheduled" | "active" | "completed";

export interface Campaign {
  id: string;
  name: string;
  channel: ChannelType | "both";
  status: CampaignStatus;
  message: string;
  attachmentUrl: string | null;
  attachmentType: "image" | "video" | null;
  templateId: string | null;
  templateVariables: Record<string, string> | null;
  audienceTag: string | null;
  phonebookFolderId: string | null;
  phonebookFolderName: string | null;
  recipientCount: number;
  deliveredCount: number;
  readCount: number;
  repliedCount: number;
  failedCount: number;
  scheduledAt: string | null;
  createdAt: string;
  voiceAgentId: string | null;
  voiceAgentName: string | null;
  whatsappCallFlowId: string | null;
  whatsappCallFlowName: string | null;
}

export interface CampaignRecipient {
  id: string;
  contactName: string | null;
  contactHandle: string | null;
  status: "pending" | "sent" | "failed";
  failureReason: string | null;
  sentAt: string | null;
  deliveredAt: string | null;
  readAt: string | null;
  repliedAt: string | null;
}

export interface PhonebookFolder {
  id: string;
  name: string;
  contactCount: number;
  contacts?: Contact[];
  createdAt: string;
  updatedAt: string;
}

export interface ImportError {
  row: number;
  message: string;
}

export interface ImportSummary {
  created: number;
  attached: number;
  skipped: number;
  errors: (ImportError & { values?: Record<string, string | null> })[];
  headers?: string[];
  linked?: number;
  duplicates?: number;
}

export type WhatsappTemplateStatus = "draft" | "pending" | "approved" | "rejected";

export interface WhatsappTemplateComponent {
  type: "HEADER" | "BODY" | "FOOTER" | "BUTTONS" | "CAROUSEL";
  cards?: { components: WhatsappTemplateComponent[] }[];
  format?: "TEXT" | "IMAGE" | "VIDEO" | "DOCUMENT";
  text?: string;
  example?: { header_handle?: string[]; body_text?: string[][] };
  buttons?: { type: string; text: string; url?: string; phone_number?: string; example?: string[] }[];
}

export interface WhatsappTemplate {
  id: string;
  apiConnectionId: string;
  name: string;
  language: string;
  category: string;
  status: WhatsappTemplateStatus;
  metaTemplateId: string | null;
  body: string;
  variables: string[];
  components: WhatsappTemplateComponent[];
  createdByUserId: string | null;
  rejectionReason: string | null;
  submittedAt: string | null;
  syncedAt: string | null;
}

export type WhatsappFlowStatus = "draft" | "published" | "deprecated";

export interface WhatsappFlow {
  id: string;
  apiConnectionId: string;
  name: string;
  status: WhatsappFlowStatus;
  categories: string[];
  syncedAt: string;
}

export interface ActivityItem {
  id: string;
  type: "message" | "campaign" | "pipeline" | "contact";
  description: string;
  timestamp: string;
  channel?: ChannelType;
}

export interface DailyMetric {
  date: string;
  whatsappSent: number;
  instagramSent: number;
  delivered: number;
  read: number;
  replied: number;
  avgResponseMinutes: number;
}

export interface CampaignDashboardTotals {
  campaignCount: number;
  recipientCount: number;
  deliveredCount: number;
  readCount: number;
  repliedCount: number;
  deliveryRate: number;
  readRate: number;
  replyRate: number;
}

export interface CampaignDashboardTrendPoint {
  date: string;
  sent: number;
  delivered: number;
  read: number;
  replied: number;
}

export interface CampaignPerformer {
  id: string;
  name: string;
  channel: ChannelType | "both";
  recipientCount: number;
  deliveredCount: number;
  readCount: number;
  repliedCount: number;
  deliveryRate: number;
  readRate: number;
  replyRate: number;
}

export interface CampaignDashboardData {
  totals: CampaignDashboardTotals;
  trend: CampaignDashboardTrendPoint[];
  topPerformers: CampaignPerformer[];
  bottomPerformers: CampaignPerformer[];
}

export type AutomationTriggerType =
  | "keyword"
  | "new-message"
  | "new-contact"
  | "no-reply"
  | "story-mention"
  | "comment-received";

export interface AutomationTrigger {
  type: AutomationTriggerType;
  keyword?: string;
  channel: ChannelType | "both";
}

export type ConditionField = "tag" | "pipelineStage" | "messageContains";
export type ConditionOperator = "is" | "contains";

export interface AutomationCondition {
  id: string;
  field: ConditionField;
  operator: ConditionOperator;
  value: string;
}

export type AutomationActionType =
  | "send-message"
  | "ai-reply"
  | "add-tag"
  | "move-pipeline-stage"
  | "assign-agent"
  | "notify-team"
  | "send-whatsapp-flow"
  | "send-instagram-dm";

export interface AutomationAction {
  screenId?: string;
  id: string;
  type: AutomationActionType;
  value: string;
}

export type AutomationStatus = "active" | "paused" | "draft";

export interface AutomationFlow {
  id: string;
  name: string;
  description: string;
  status: AutomationStatus;
  trigger: AutomationTrigger;
  conditions: AutomationCondition[];
  actions: AutomationAction[];
  triggeredCount: number;
  lastTriggeredAt: string | null;
  createdAt: string;
}

export type ApiConnectionStatus = "connected" | "disconnected";
export type ApiConnectionOnboardingType = "manual" | "coexistence";

export interface ApiConnection {
  id: string;
  channel: ChannelType;
  label: string;
  accountName: string;
  identifier: string;
  status: ApiConnectionStatus;
  hasAppSecret: boolean;
  wabaId: string | null;
  phoneNumberId: string | null;
  instagramAccountId: string | null;
  twilioAccountSid: string | null;
  twilioPhoneNumber: string | null;
  callingEnabled: boolean;
  callingStatus: "disabled" | "pending" | "active";
  callingVerifiedAt: string | null;
  connectedAt: string | null;
  onboardingType: ApiConnectionOnboardingType;
  smbAppLinkedAt: string | null;
  waBusinessAppPhoneNumber: string | null;
  webhooks: ApiConnectionWebhook[];
}

export interface ApiConnectionWebhook {
  label: string;
  url: string;
  verifyToken?: string;
}

export type WhatsappCallFlowStatus = "active" | "paused";
export type WhatsappCallFlowNodeType = "question" | "menu" | "transfer_human" | "end_call";

export interface WhatsappCallFlowNode {
  id: string;
  type: WhatsappCallFlowNodeType;
  prompt: string;
  options?: string[] | null;
  variable_key?: string | null;
  input_type?: string | null;
}

export type WhatsappCallFlowConversationMode = "scripted" | "ai_conversation";
export type WhatsappCallFlowVoiceMode = "text_only" | "ai_voice";
export type WhatsappCallFlowLanguage = "en" | "hi" | "te";

export interface WhatsappCallFlow {
  id: string;
  apiConnectionId: string | null;
  name: string;
  status: WhatsappCallFlowStatus;
  greetingMessage: string;
  nodes: WhatsappCallFlowNode[];
  fallbackMessage: string | null;
  maxRetries: number;
  conversationMode: WhatsappCallFlowConversationMode;
  aiConversationGoal: string | null;
  voiceMode: WhatsappCallFlowVoiceMode;
  language: WhatsappCallFlowLanguage;
  createdAt: string;
}

export type ChatMenuFlowStatus = "active" | "paused";
export type ChatMenuFlowChannel = "whatsapp" | "web" | "both";
export type ChatMenuFlowNodeType = "menu" | "content" | "condition";
export type ChatMenuFlowRenderAs = "button" | "list";

export interface ChatMenuFlowButton {
  id: string;
  label: string;
  nextNodeId: string;
}

export interface ChatMenuFlowNode {
  position?: { x: number; y: number };
  condition?: { field: "tag" | "location" | "pipeline_stage_id" | "message"; value: string };
  id: string;
  type: ChatMenuFlowNodeType;
  message: string;
  mediaUrl?: string | null;
  mediaType?: string | null;
  renderAs?: ChatMenuFlowRenderAs;
  listButtonLabel?: string | null;
  buttons: ChatMenuFlowButton[];
}

export interface ChatMenuFlow {
  id: string;
  name: string;
  channel: ChatMenuFlowChannel;
  status: ChatMenuFlowStatus;
  triggerKeyword: string | null;
  entryNodeId: string;
  nodes: ChatMenuFlowNode[];
  createdAt: string;
}

export type WhatsappCallDirection = "outbound" | "inbound";
export type WhatsappCallStatus =
  | "ringing"
  | "in_progress"
  | "completed"
  | "failed"
  | "missed"
  | "needs_human_followup";

export interface WhatsappCallFollowupAssignee {
  id: string;
  name: string;
}

export interface WhatsappCall {
  id: string;
  callFlowId: string | null;
  callFlowName: string | null;
  contactId: string | null;
  contactName: string | null;
  conversationId: string | null;
  direction: WhatsappCallDirection;
  status: WhatsappCallStatus;
  answeredBy: "human_agent" | "ai_sidecar" | null;
  metaCallId: string | null;
  sdpExchangeStatus: "pending_offer" | "offer_sent" | "offer_received" | "answer_received" | "connected" | "failed";
  remoteSdpOffer: string | null;
  permissionRequestStatus: "sent" | "delivered" | "read" | "failed" | null;
  permissionRequestFailureReason: string | null;
  transcript: unknown[];
  collectedVariables: Record<string, unknown>;
  needsHumanFollowup: boolean;
  humanFollowupAssignedTo: WhatsappCallFollowupAssignee | null;
  humanFollowupCompletedAt: string | null;
  startedAt: string | null;
  endedAt: string | null;
  createdAt: string;
}

export type TeamMemberRole = "superadmin" | "admin" | "manager" | "agent" | "branch_manager" | "staff";
export type TeamMemberStatus = "active" | "invited";

export interface TeamMember {
  id: string;
  numericId: number;
  name: string;
  email: string;
  avatarUrl: string;
  role: TeamMemberRole;
  status: TeamMemberStatus;
  addedAt: string;
  companyId: string | null;
  staffBranchId: string | null;
}

export type CompanyStatus = "active" | "suspended";

export interface Company {
  id: string;
  name: string;
  status: CompanyStatus;
  createdAt: string;
}

export interface NotificationPreferences {
  newMessageAlerts: boolean;
  campaignCompleted: boolean;
  automationTriggered: boolean;
  dailySummaryEmail: boolean;
  weeklyAnalyticsReport: boolean;
  soundAlerts: boolean;
  whatsappCallAlerts: boolean;
  voiceCallAlerts: boolean;
  templateStatusAlerts: boolean;
}

export type NotificationType =
  | "new_message"
  | "campaign_completed"
  | "campaign_failed"
  | "automation_triggered"
  | "whatsapp_call_missed"
  | "whatsapp_call_completed"
  | "whatsapp_call_ringing"
  | "voice_call_completed"
  | "voice_call_missed"
  | "voice_call_ringing"
  | "template_approved"
  | "template_rejected"
  | "chatbot_handoff"
  | "job_failed";

export interface AppNotification {
  id: string;
  type: NotificationType;
  title: string;
  body: string;
  data: Record<string, unknown>;
  readAt: string | null;
  createdAt: string;
}

export interface AiAssistantSettings {
  baseUrl: string;
  apiKey: string | null;
  model: string;
  voiceBaseUrl: string | null;
  voiceApiKey: string | null;
  sttModel: string;
  sttUrl: string | null;
  ttsModel: string;
  ttsVoice: string;
  ttsUrl: string | null;
}

export interface AiChatMessage {
  id: string;
  role: "user" | "assistant";
  content: string;
  timestamp: string;
}

export type ChatbotStatus = "active" | "inactive";

export type ChatbotChannel = "website" | "instagram" | "whatsapp";

export interface Chatbot {
  id: string;
  name: string;
  status: ChatbotStatus;
  widgetKey: string;
  allowedOrigins: string[];
  welcomeMessage: string | null;
  generalFallbackEnabled: boolean;
  channels: ChatbotChannel[];
  apiConnectionId: string | null;
  apiConnectionName?: string | null;
  createdAt: string;
}

export type ChatbotTrainingEntrySource = "manual" | "ai";

export interface ChatbotTrainingEntry {
  id: string;
  question: string;
  answer: string;
  source: ChatbotTrainingEntrySource;
  createdAt: string;
}

export interface ChatbotTrainingCandidate {
  question: string;
  answer: string;
}

export type VoiceAgentStatus = "active" | "paused";
export type VoiceAgentVoiceMode = "tts" | "recorded";
export type QualificationFieldType = "text" | "number" | "boolean" | "choice";

export interface VoiceAgentQualificationCriterion {
  key: string;
  label: string;
  question: string;
  type: QualificationFieldType | string;
}

export interface VoiceAgent {
  id: string;
  name: string;
  status: VoiceAgentStatus;
  voiceMode: VoiceAgentVoiceMode;
  ttsVoiceId: string | null;
  greetingAudioUrl: string | null;
  qualificationCriteria: VoiceAgentQualificationCriterion[];
  qualificationPassCriteria: string | null;
  maxCallAttempts: number;
  systemPrompt: string | null;
  createdAt: string;
}

export type BranchStatus = "active" | "inactive";

export interface Branch {
  id: string;
  apiConnectionId: string | null;
  businessTypeId: number | null;
  name: string;
  slug: string;
  address: string | null;
  latitude: number | null;
  longitude: number | null;
  phone: string | null;
  status: BranchStatus;
  operatingHours: Record<string, unknown> | null;
  holidays: Record<string, unknown> | null;
  timezone: string;
  minOrderAmount: number | null;
  defaultDeliveryCharge: number | null;
  deliveryRadiusKm: number | null;
  currency: string;
  isDefault: boolean;
  createdAt: string;
}

export interface Category {
  id: string;
  parentId: string | null;
  name: string;
  slug: string;
  imageUrl: string | null;
  sortOrder: number;
  isActive: boolean;
  createdAt: string;
}

export interface ProductVariant {
  id: string;
  productId?: string;
  name: string;
  attributes: Record<string, unknown> | null;
  sku: string | null;
  priceDelta: number;
  stockTracked: boolean;
  isActive: boolean;
}

export interface AddonDefinition {
  id: string;
  name: string;
  price: number;
  maxQuantity: number;
  isActive: boolean;
  createdAt: string;
}

export interface Product {
  id: string;
  categoryId: string | null;
  brand: string | null;
  name: string;
  sku: string | null;
  metaRetailerId: string | null;
  metaSyncedAt: string | null;
  metaSyncState?: "local" | "pending" | "synced" | "conflict" | "error" | "remote_deleted";
  metaSyncError?: string | null;
  description: string | null;
  images: string[];
  basePrice: number;
  salePrice: number | null;
  taxRateBp: number;
  weightGrams: number | null;
  dimensions: Record<string, unknown> | null;
  attributes: Record<string, unknown>;
  deliveryAvailable: boolean;
  pickupAvailable: boolean;
  isService: boolean;
  isActive: boolean;
  availability: "in_stock" | "out_of_stock" | "preorder" | "discontinued";
  condition: "new" | "refurbished" | "used";
  productUrl: string | null;
  gtin: string | null;
  mpn: string | null;
  variants: ProductVariant[];
  addons: AddonDefinition[];
  createdAt: string;
}

export interface CommerceSetting {
  apiConnectionId?: string | null;
  syncEnabled?: boolean;
  lastSyncAt?: string | null;
  syncError?: string | null;
  paymentConfigurationName?: string | null;
  whatsappPayEnabled?: boolean;
  razorpayConfigured?: boolean;
  razorpayWebhookConfigured?: boolean;
  businessTypeId: number | null;
  metaCatalogId: string | null;
  currency: string;
  defaultTaxRateBp: number;
  orderNumberPrefix: string | null;
  sessionTimeoutMinutes: number;
  settings: Record<string, unknown>;
}

export interface InventoryRow {
  id: number;
  branchId: string | null;
  branchName: string | null;
  productId: string | null;
  productName: string | null;
  productVariantId: string | null;
  productVariantName: string | null;
  stockQuantity: number;
  lowStockThreshold: number | null;
  trackStock: boolean;
  updatedAt: string;
}

export interface BranchProductAvailability {
  branchId: string;
  productId: string;
  isAvailable: boolean;
}

export interface BranchProductPrice {
  branchId: string;
  productId: string;
  productVariantId: string | null;
  price: number;
}

export type VoiceCallDirection = "inbound" | "outbound";
export type VoiceCallMedium = "browser_simulation" | "telephony";
export type VoiceCallStatus =
  | "queued"
  | "ringing"
  | "in_progress"
  | "completed"
  | "failed"
  | "no_answer"
  | "needs_human_followup";
export type VoiceCallQualificationOutcome = "qualified" | "not_qualified" | "uncertain";

export interface VoiceCallTranscriptTurn {
  role: "agent" | "lead";
  text: string;
  at?: string;
}

export interface VoiceCallFollowupAssignee {
  id: string;
  name: string;
}

export interface VoiceCall {
  id: string;
  voiceAgentId: string | null;
  contactId: string | null;
  conversationId: string | null;
  direction: VoiceCallDirection;
  medium: VoiceCallMedium;
  status: VoiceCallStatus;
  recordingUrl: string | null;
  transcript: VoiceCallTranscriptTurn[];
  qualificationFields: Record<string, unknown> | unknown[];
  qualificationOutcome: VoiceCallQualificationOutcome | null;
  qualificationSummary: string | null;
  needsHumanFollowup: boolean;
  humanFollowupAssignedTo: VoiceCallFollowupAssignee | null;
  humanFollowupCompletedAt: string | null;
  startedAt: string | null;
  endedAt: string | null;
  createdAt: string;
}

export type OrderStatus =
  | "pending"
  | "confirmed"
  | "preparing"
  | "ready"
  | "out_for_delivery"
  | "delivered"
  | "completed"
  | "cancelled";

export type OrderFulfillmentType = "delivery" | "pickup";

export interface OrderItem {
  id: number;
  productId: string | null;
  productVariantId: string | null;
  nameSnapshot: string;
  unitPriceSnapshot: number;
  quantity: number;
  selectedOptions: Record<string, unknown> | null;
  lineTotal: number;
}

export interface Order {
  id: string;
  branchId: string | null;
  branchName: string | null;
  contactId: string | null;
  contactName: string | null;
  conversationId: string | null;
  orderNumber: string;
  status: OrderStatus;
  fulfillmentType: OrderFulfillmentType;
  deliveryAddress: string | null;
  deliveryLat: number | null;
  deliveryLng: number | null;
  subtotal: number;
  taxTotal: number;
  deliveryCharge: number;
  discountTotal: number;
  grandTotal: number;
  currency: string;
  paymentMethod: string;
  paymentStatus: string;
  assignedStaffUserId: string | null;
  notes: string | null;
  placedAt: string | null;
  items: OrderItem[];
  createdAt: string;
}

export type OrderSessionStatus = "active" | "completed" | "abandoned" | "expired";

export interface OrderSession {
  id: string;
  conversationId: string | null;
  contactId: string | null;
  contactName: string | null;
  branchId: string | null;
  branchName: string | null;
  status: OrderSessionStatus;
  step: string;
  cartTotal: number;
  orderId: string | null;
  lastInteractionAt: string | null;
  expiresAt: string | null;
  createdAt: string;
}

export interface CommerceSalesReportRow {
  period: string;
  orderCount: number;
  revenue: number;
}

export interface CommerceSalesByBranchRow {
  branchId: string | null;
  branchName: string | null;
  orderCount: number;
  revenue: number;
}

export interface CommerceTopProductRow {
  productId: string | null;
  name: string;
  totalQuantity: number;
  totalRevenue: number;
}

export type DeliveryZoneType = "radius" | "polygon";

export interface DeliveryZone {
  id: string;
  branchId: string;
  name: string;
  type: DeliveryZoneType;
  radiusKm: number | null;
  polygon: Record<string, unknown> | null;
  deliveryCharge: number;
  freeDeliveryThreshold: number | null;
  minOrderAmount: number | null;
  isActive: boolean;
  sortOrder: number;
  createdAt: string;
}

export type PaymentMethod = "cod" | "upi" | "gateway:razorpay" | "gateway:whatsapp";
export type PaymentStatus = "pending" | "paid" | "failed" | "refunded";

export interface Payment {
  id: string;
  orderId: string | null;
  orderNumber: string | null;
  method: PaymentMethod | string;
  amount: number;
  status: PaymentStatus;
  providerReference: string | null;
  failureReason: string | null;
  paidAt: string | null;
  createdAt: string;
}

export const QUICK_REPLIES: string[] = [
  "Thanks for reaching out! How can I help you today?",
  "Our team will get back to you within a few hours.",
  "You can find our pricing details on our website's pricing page.",
  "Would you like to schedule a call with our sales team?",
];
