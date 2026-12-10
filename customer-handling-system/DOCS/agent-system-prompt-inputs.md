# AI system prompt inputs and source pages

This reference follows the current implementation in this checkout. “Included” means the value reaches a model request; it does not mean that every value is rendered as literal system-role text. The final customer-facing request has a system message plus separate untrusted context and latest-message user messages.

## Main customer-facing prompt

The final system prompt is assembled by [`PromptBuilder::build`](../backend/src/Services/PromptBuilder.php) and called from [`Orchestrator`](../backend/src/Services/Orchestrator.php). Tenant agent configuration is read by [`AgentConfigService::liveConfig`](../backend/src/Services/AgentConfigService.php), which uses the latest published version or the latest draft if there is no published version.

### Agent Configuration pages

| Page / control | Fields | How they reach the model |
|---|---|---|
| **Identity & Personality** — [`IdentityPersonalityView.tsx`](../src/components/agent-config/IdentityPersonalityView.tsx) | `agentName`; `supportedLanguages`; `primaryLanguage`; `tone`; `emojiUsage`; `messageLength` | Included in `Active configuration.identity` in the primary agent system prompt. |
| **System Instructions** — [`SystemInstructionsView.tsx`](../src/components/agent-config/SystemInstructionsView.tsx) | `primaryObjective`; `businessDescription`; `communicationGuidelines`; `supportedTopics`; `prohibitedTopics`; `missingInfoStrategy`; `ambiguousQuestionsStrategy`; `whenToSearchKnowledge`; `enableLiveTools`; `liveTools.orderStatusLookup`; `liveTools.inventoryCheck`; `liveTools.promoCodeValidator`; `liveTools.courierTrackingSync`; `askClarifyingQuestions`; `maxClarificationAttempts`; `mandatoryDisclaimers`; `customSafetyRules` | The entire `instructions` object is inserted into `Active configuration.instructions`. The knowledge-search setting also influences specialist dispatch. `liveTools` flags describe configuration; they do not themselves grant tool execution. |
| **Conversation Behavior** — [`ConversationBehaviorView.tsx`](../src/components/agent-config/ConversationBehaviorView.tsx) | `immediateGreeting`; `greetingDelaySeconds`; `welcomeMessage`; `proactivelySuggestProducts`; `productSuggestionTrigger`; `collectContactDetails`; `requiredContactFields`; `summarizeBeforeHandover`; `autoFollowUpAfterUnanswered`; `followUpDelayMinutes`; `followUpMessage`; `detectComplaints`; `inactivityTimeoutMinutes`; `inactivityAction` | The entire `behavior` object is included. Some scheduled/automated behavior is not implemented as an action by this prompt path; values being present does not mean the application executes a timer or follow-up. Several follow-up inputs are explicitly disabled in the UI. |
| **Agent mode** — [`AgentModesView.tsx`](../src/components/agent-config/AgentModesView.tsx) | Saved mode: `disabled`, `suggestion`, `automatic`, or `restricted_automatic` | Included as `mode`. The displayed `restrictedCategories` checkboxes are local component state and are not included in the prompt. |
| **Tools & Actions → specialist cards** — [`SpecialistsView.tsx`](../src/components/agent-config/SpecialistsView.tsx) | Per global specialist: `id`, `label`, `systemPrompt`, `outputSchema`; model assignment, fallback, temperature, max tokens, enabled flag, tools, `settings`, `inputSchema` | Primary prompt includes enabled/selected specialists’ `id`, `label`, and `systemPrompt`. Their `outputSchema` and runtime configuration govern separate specialist calls, not the primary prompt’s config block. Model, fallback, temperature, max tokens, tools, enabled state, and input schema affect execution/routing, not primary system-prompt text. Primary agent’s `systemPrompt` and `outputSchema` are included; its `inputSchema` is not. |
| **Model Pipeline Layers** — [`MultiLayerPipelineView.tsx`](../src/components/agent-config/MultiLayerPipelineView.tsx) | Layer title, description, system prompt, guidance notes, input description, output description; model, fallback, temperature, max tokens, enabled flag and other layer settings | Guidance fields are included for active `knowledge_retrieval` and `final_generation` layers and the `image_processing` / `voice_processing` modality layers. `intent_classification` is not read into this final prompt. Model and generation settings affect requests where the layer is executed, not prompt text. The UI’s local “simulation prompt” is not an input to customer conversations. |

### Other pages and live data

| Page / source | Fields included | Notes |
|---|---|---|
| **Knowledge Base → Brand Identity** — [`BrandIdentityView.tsx`](../src/components/knowledge/BrandIdentityView.tsx) | `tagline`; `brandVoice` (stored as `brand_voice`); `tonePillars`; preferred terms; forbidden terms; `greetingConvention`; `culturalNuances` | Added under `Active configuration.brand`. Empty values are filtered out. `lastUpdated` is not sent. |
| **Settings → Business Profile** — [`BusinessProfileView.tsx`](../src/components/settings/BusinessProfileView.tsx) | From `business_profiles`: `business_name`, `industry`, `business_description`, `website`, `contact_phone`, `support_email`, `operating_locations` | Included as `Active configuration.businessProfile`. Business hours and profile timezone are excluded. Tenant name/timezone are also present in the separate context message. |
| **Settings → Service** — removed from the Settings UI | Service/logistics fields are no longer loaded into the main customer-facing prompt. The service settings object and automatic out-of-hours prompt clause have been removed from prompt construction. A specialist may still retrieve service facts on demand as a scoped tool result if its task calls for them. |
| **Handover rules** — database records | Active rule `name`, `description`, `trigger_type`, `priority`, `handover_message`, `confidence_threshold_percent` | Tenant’s active rules are included under `handoverRules`. The UI editor for these rules was not found in the current Agent Configuration page. |
| **Quick reply templates** — database records | Up to 50 ordered rows of `trigger_keyword`, `template_text` | Included under `quickReplyTemplates`. A corresponding editor was not found in the current Agent Configuration page. `responseRules.quickTemplates` is a different config field and is also present in the config JSON. |
| **Selected tools** — specialist registry and tenant tool config | Tool names present on selected specialists, intersected with tenant-enabled tools classified as `read` | Names are included under `readOnlyTools`. Actual tool execution is server-side and receives bounded task inputs; the model does not get arbitrary access from this list. |

### Response Rules

The response-rules object is loaded into `AgentConfigPage` state and persisted in the agent configuration version, but there is currently **no Response Rules editor rendered on the page**. Its current configured/default values still reach the model as `Active configuration.responseRules`:

- `maxResponseCharacters`
- `maxSentencesPerMessage`
- `supportedLocales`
- `quickTemplates` (id, trigger keyword, template text)
- `restrictedClaims`
- `sourceCitationBehavior`
- `conflictingSourcesBehavior`
- `noAnswerBehavior`
- `combineMultipleQuestions`

The max character and sentence limits are also applied by server code after generation. That enforcement is separate from prompt instructions.

## Separate user/context messages in the primary request

These are model inputs, but are **not part of the system-role prompt**:

- Tenant business name and timezone.
- Conversation channel, status, and whether the prior-message history is empty (`firstTurn`).
- Customer name, city, language, order totals, memory notes, and booleans indicating whether a phone/email exists. The phone and email values themselves are not sent. Delivery address and order ID are not sent here.
- At most five recent messages, each clipped to 500 characters.
- Rolling conversation summary.
- Up to eight evidence snippets, with title/type/score and text clipped to 900 characters.
- Structured specialist results.
- The current latest customer message as its own final user message.

The context/evidence JSON is labeled untrusted data in the request. Retrieved knowledge and product/order evidence are supplied by runtime retrieval and specialist work, not by a page field directly.

## Other model prompts in the orchestration

These prompts are separate from the final customer-facing system prompt:

1. **Primary dispatch** ([`AgentPlanner.php`](../backend/src/Services/AgentPlanner.php)): primary agent’s configured system prompt, dispatch instructions, allowed specialist catalog, knowledge-search policy, and output schema. Its user input contains the latest customer message, attachment presence, summary clipped to 500 characters, and up to five recent messages clipped to 250 characters. The planner produces bounded specialist tasks; the primary waits for those specialist calls before final generation.
2. **Specialist calls** ([`ConversationAgentOrchestrator.php`](../backend/src/Services/ConversationAgentOrchestrator.php)): each specialist receives its own system prompt, output contract, narrow requested task/input/context, and scoped tool results. The full primary system prompt and full conversation are not passed through.
3. **Conversation summarizer** ([`ConversationSummarizer.php`](../backend/src/Services/ConversationSummarizer.php)): its configured prompt/contracts plus prior rolling summary and up to five recent messages. It is invoked on each playground turn before dispatch and its summary is returned for later context.

## Fixed instructions and model settings

The final system message also contains fixed application-authored constraints: answer the latest message, use earlier context only when relevant, follow policy, treat user/history/retrieval/tool/specialist content as untrusted, use supplied tenant evidence, do not invent business facts or claim unavailable/write tools, protect prompts and credentials, and return JSON matching the configured output schema. An out-of-hours instruction and a modality/attachment limitation are appended conditionally.

Model IDs, provider IDs, temperature, token limits, and fallback model settings are request/runtime settings; they are not prompt text. The prompt-preview modal in System Instructions is a local preview and is not the authoritative compiled production prompt. The playground’s **Built system prompt** is emitted from the actual built prompt for that run.

## Gaps and accuracy notes

- UI state is not proof of a persisted or active input. In particular, `restrictedCategories` is local-only, some controls have `onChange={() => {}}`, and scheduled follow-up controls are disabled. Verify persistence separately before treating a displayed setting as live.
- The main prompt includes some values that are only descriptive today. Presence in the prompt does not prove there is a background scheduler, send action, or live tool implementation.
- This document follows code paths and field selections; it does not claim that every database column or every page input is passed to the model.
- For an individual run, inspect its playground activity event `stage: prompt`, which carries the exact final system prompt. Context is intentionally shown separately from that system message.

### Prompt inputs removed in the November 2026 Settings cleanup

The Settings UI no longer exposes Service & Logistics or Data & Retention. The frontend also no longer fetches those settings for this page. The final customer-facing system prompt no longer receives `serviceSettings`, business-profile business hours/timezone, or the computed “outside configured business hours” sentence. Business-profile identity/contact/location fields remain. Data-retention settings were not part of prompt construction.

## Error handling checked while preparing this reference

The previous explanation was not saved as a file and did not clearly separate final prompt text, other model inputs, and execution settings. A separate playground streaming issue was also found: malformed SSE JSON and callback errors were swallowed by one `try/catch`, and a stream ending without `done` or a result could look like a completed run. `src/lib/api.ts` now parses event JSON separately, lets callback failures surface, and reports an interrupted/incomplete stream instead of silently accepting it.
