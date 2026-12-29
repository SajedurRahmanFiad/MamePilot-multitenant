# Set up Messenger and WhatsApp for MamePilot

This guide explains how the MamePilot team prepares two separate Meta apps and how a business connects its own Facebook Page, Instagram professional account, or WhatsApp Business account from MamePilot Settings. It is written for someone who has not used Meta for Developers before.

> **Keep the apps separate.** Create one app named for MamePilot Messenger and another named for MamePilot WhatsApp. Use each app's own App ID, App Secret, product permissions, login configuration, and webhook signature. Never paste either App Secret into a client-facing screen, chat, source code, or a public document.

## What you are setting up

- **Messenger app:** lets a client administrator choose a Facebook Page and authorizes MamePilot to manage its Messenger conversations.
- **Instagram inbox:** uses the Messenger app to connect an Instagram professional account linked to a Facebook Page and authorizes MamePilot to handle Instagram direct messages.
- **WhatsApp app:** runs WhatsApp Embedded Signup, so a client administrator can choose or create a WhatsApp Business account and phone number for MamePilot.
- **MamePilot Settings:** a Developer enters the two app IDs, two secrets, and the matching login configuration IDs once. Tenant admins then use the Connect button in their own channel settings.
- **Meta approval:** connecting the flow in Development mode is for app-role testers. Serving unrelated client businesses requires business verification/Tech Provider onboarding and the applicable Advanced Access/App Review approvals.

Meta renames dashboard sections from time to time. Use the linked Meta documentation as the source of truth if a button label differs.

## Part 1 — Prepare the MamePilot website

Before making the Meta apps, collect these details from the person who manages MamePilot hosting:

1. MamePilot's main deployment address: **`https://app.fiad.me`**.
2. Tenant workspaces use subdomains beneath it, for example **`https://shop1.app.fiad.me`**, **`https://shop2.app.fiad.me`**, and so on. The tenant subdomain is the part that changes; the ending **`.app.fiad.me`** is shared.
3. The exact callback addresses shown in MamePilot's Messenger and WhatsApp settings. In central mode, they are usually `https://app.fiad.me/api/messenger-webhook.php` and `https://app.fiad.me/api/whatsapp-webhook.php`; use the actual platform URLs, including any custom path.
4. A working public privacy policy and business website for the Meta app records.
5. Access to MamePilot Platform Admin, with the Developer permission that allows saving shared platform settings.

The website and both webhook addresses must be publicly reachable over HTTPS. Do not use a computer-only address such as `localhost` for a live Meta configuration.

## Part 2 — Create the two Meta apps

You need a personal Facebook account that is permitted to manage the MamePilot business portfolio. Meta may ask you to create or select a business portfolio during setup.

1. Open [Meta for Developers](https://developers.facebook.com/apps/) and sign in.
2. Choose **Create app**.
3. Create the first app for Messenger. Give it a clear name, for example **MamePilot Messenger**. Select a business app/use case that supports Facebook Login for Business and messaging. If prompted, connect the MamePilot business portfolio.
4. Complete the app's basic information: contact email, app icon, category, privacy policy URL, and any requested data deletion instructions.
5. Repeat the process to create a second app named **MamePilot WhatsApp**. Choose the WhatsApp use case and connect it to the same MamePilot business portfolio.
6. In each App Dashboard, note its **App ID**. Find the corresponding **App Secret** under **App settings > Basic**. Treat the secret like a password.
7. Add the people who will test the integration under **App roles** as administrators, developers, or testers. During development, only app-role people can use permissions that have not yet received Advanced Access.

Meta overview: [Create an app](https://developers.facebook.com/docs/development/create-an-app/) and [Facebook Login for Business](https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business/).

## Part 3 — Configure the Messenger app

This section sets up a client-facing Facebook Page connection. It is separate from WhatsApp onboarding.

### Add Messenger and Login for Business

1. Open the **MamePilot Messenger** app in Meta for Developers.
2. Add/configure the Messenger Platform product and Facebook Login for Business. Pick the login method that supports business asset selection; do not use a plain personal Facebook login flow.
3. In **Facebook Login for Business > Settings**, set the website domain and login allowlist as described in [Which MamePilot domain goes in each Meta field?](#which-mamepilot-domain-goes-in-each-meta-field) below. Enable the OAuth and JavaScript SDK options Meta requires for the flow. Save.
4. In **Facebook Login for Business > Configurations**, create a configuration for Messenger Page onboarding. When Meta asks for a configuration type/variation, choose **General**. This is expected: **WhatsApp Embedded Signup** is the special WhatsApp setup flow and belongs in the separate WhatsApp app. Give the Messenger configuration a recognizable name, such as **MamePilot Messenger Pages**.
5. Choose **User access token** for the access-token type. MamePilot asks a person who manages the Page to connect it, then uses the returned user authorization to find the selected Page.
6. Under assets, include **Pages**. Select the permissions needed by MamePilot's Messenger inbox: `pages_show_list`, `pages_messaging`, `pages_read_engagement`, and `pages_manage_metadata`. Meta currently lists `business_management` as a dependency for several of these Messenger permissions, so include it if Meta requires it in the configuration. Do not select the WhatsApp Embedded Signup variation or unrelated assets such as ad accounts and catalogs. Meta's configuration builder defines the assets and permissions requested during login; the app must also receive the required access through App Review before ordinary client businesses can use it.
7. Save the configuration and copy its numeric **Configuration ID**. This is the Messenger configuration ID, not the App ID.

### Enable Instagram direct messages

Instagram inbox access is part of the **MamePilot Messenger** app and Login for Business configuration. It is for Instagram professional accounts (Business or Creator) linked to a Facebook Page; it does not connect personal Instagram accounts or manage post comments.

1. In the Messenger app's Login for Business configuration, request `instagram_basic` and `instagram_manage_messages` in addition to the Page permissions above. Meta may also require `pages_show_list` and `pages_manage_metadata` to discover the linked Page and subscribe the Instagram account.
2. In the app's **Webhooks** configuration, add the **Instagram** object and subscribe to the `messages` field using the MamePilot Messenger webhook URL and verify token. This is the same callback URL used for Messenger, usually `https://app.fiad.me/api/messenger-webhook.php`. Keep the **Page** object configured for Messenger as well.
3. Ensure the Instagram account is a professional account linked to the Page the user selects during MamePilot's Connect flow.
4. Request the required Advanced Access/App Review for the Instagram permissions before enabling connections for businesses that are not app-role testers.

MamePilot displays Instagram conversations in the Inbox separately from Messenger, with replies and media. AI automation, customer profile controls, reactions, and reply-to-message actions are not available for Instagram conversations yet. Meta's permission, account eligibility, and review requirements can change; confirm current requirements in [Instagram Messaging API](https://developers.facebook.com/docs/messenger-platform/instagram/) and [Instagram webhooks](https://developers.facebook.com/docs/graph-api/webhooks/getting-started/webhooks-for-instagram/).

Meta documentation: [Facebook Login for Business](https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business/), [Messenger Platform overview](https://developers.facebook.com/documentation/business-messaging/messenger-platform/overview), and [Messenger webhooks](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks).

### Configure the Messenger webhook

1. In the Messenger app, open **Webhooks** (sometimes listed under Messenger settings).
2. Choose the **Page** object.
3. Enter the exact MamePilot Messenger webhook URL and the shared webhook verify token that the MamePilot Developer will save in Part 7.
4. Subscribe to the message and delivery events needed by the inbox. MamePilot currently processes messages, postbacks, delivery/read receipts, echoes, edits, reactions, referrals, and opt-ins.
5. Complete Meta's verification check and save the webhook.
6. In the Messenger product settings, ensure the Page subscription supports these same events after the client connects. MamePilot subscribes the selected Page during onboarding; the app-level webhook must also be configured to receive them.

Meta expects a public HTTPS webhook and uses the verify token to check that the endpoint belongs to your service. MamePilot checks incoming webhook signatures using the Messenger app's secret.

## Part 4 — Complete WhatsApp Tech Provider onboarding

**Tech Provider status is a Meta approval, not a MamePilot setting.** It allows an app/business to access business assets belonging to client businesses. It does not replace the separate App Review/Advanced Access step.

1. Open the **MamePilot WhatsApp** app and select its WhatsApp use case.
2. Confirm it is connected to the correct MamePilot business portfolio.
3. In the app's WhatsApp use case, open **Tech Provider onboarding**. Meta currently describes this under **Use cases > Customize > WhatsApp > Tech Provider onboarding**.
4. Complete **business verification** for MamePilot. Use consistent legal business details, address, phone, email, website, and documents. The person submitting must be able to confirm the business connection.
5. When verification is complete, start **App Review** from this onboarding page.
6. Complete the app settings, including privacy policy and app information.
7. Request **Advanced Access** for `whatsapp_business_management` and `whatsapp_business_messaging`. MamePilot uses these to access a client's WhatsApp account and send/receive messages.
8. Provide clear written explanations and screen recordings. Meta's current Tech Provider instructions ask for evidence that the app can send a message and that a message template can be created. Use a real test business/number that you control or an approved partner's setup. Do not claim a capability the submitted app does not demonstrate.
9. Submit and respond to any reviewer questions in the Meta dashboard. Wait for approval before inviting ordinary client businesses to connect.

If a Solution Partner is formally helping with WhatsApp services, use Meta's **Onboard with a Solution Partner** path and follow that partner's instructions. Do not enter another company's App ID unless that partnership is in place.

Meta's current checklist: [Become a Tech Provider](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/get-started-for-tech-providers/), [App Review](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/app-review), and [Tech Provider requirements](https://developers.facebook.com/docs/development/release/tech-providers/).

## Part 5 — Build WhatsApp Embedded Signup v4

Embedded Signup is the Meta-hosted guided setup that appears inside MamePilot when a client clicks **Connect WhatsApp**. The client signs into Meta and chooses the business assets they want to share. MamePilot does not ask them to copy an access token.

1. Open the **MamePilot WhatsApp** app in Meta for Developers.
2. Confirm that the app has completed Tech Provider onboarding or is proceeding through the approved onboarding track.
3. Open **Facebook Login for Business > Settings**. Set the website domain and login allowlist as described below. Enable the settings required by the current Embedded Signup documentation, including OAuth login, web OAuth, HTTPS, strict redirect matching, embedded browser login, and JavaScript SDK login, where shown.
4. Open **Facebook Login for Business > Configurations** and choose **Create from template**.
5. Select **WhatsApp Embedded Signup Configuration With 60 Expiration Token** if that template is available. Otherwise create a configuration and explicitly choose the **WhatsApp Embedded Signup** variation. For current v4, select **Embedded Signup** and add the **Cloud API** product. Use WhatsApp's business-app onboarding option only if you want clients to connect an existing WhatsApp Business mobile-app number (Coexistence); that option has extra eligibility and phone confirmation steps.
6. Keep the selection limited to WhatsApp assets and permissions needed for the service. For Cloud API, Meta lists the WhatsApp account/Messaging account assets and `whatsapp_business_management` plus `whatsapp_business_messaging` as required permissions. Do not add catalogs, ad accounts, or Pages unless MamePilot is intentionally offering those features in this flow.
7. Save the configuration and copy its **Configuration ID**. Check that the configuration is v4 and belongs to the **WhatsApp app**, not the Messenger app.
8. Open the app's **Webhooks** settings. Use the WhatsApp callback URL from Part 1, the same verify token intended for MamePilot, and subscribe at minimum to `account_update` plus the message and status events the integration uses. The WhatsApp webhook must be subscribed to the client's Messaging account after signup; MamePilot performs the account subscription when the onboarding data is returned.
9. Confirm the WhatsApp app has a working webhook endpoint, valid TLS certificate, and the phone/number registration and message handling required by Meta before requesting review.

Meta's current v4 guide says v2 and v3 reached their deprecation date on **October 15, 2026**. Use v4 for new setup. The guide also requires Tech Provider/Solution Partner status, a valid SSL certificate, and the `account_update` webhook for customer onboarding. As of this guide's check, Meta lists Graph API **v27.0** as the latest version; check Meta's changelog before future upgrades.

References: [Embedded Signup implementation](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation/), [Embedded Signup v4](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/version-4/), [Embedded Signup versions](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/versions/), and [Onboarding customers as a Tech Provider](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-customers-as-a-tech-provider/).

## Which MamePilot domain goes in each Meta field?

MamePilot's platform address is **`app.fiad.me`**. Each customer has a workspace address such as **`shop1.app.fiad.me`**. These addresses are used in different Meta settings, so use the right one for each field.

| Meta field | Messenger app value | Why |
| --- | --- | --- |
| **App Domains** (App settings > Basic) | `app.fiad.me` | This is the parent domain of MamePilot. Do not add a customer's workspace here. |
| **Allowed Domains for the JavaScript SDK** (Facebook Login for Business > Settings) | `app.fiad.me` plus each tenant hostname that opens Messenger login, such as `shop1.app.fiad.me`. Enter hostname only, without `https://` or `/`. | The login button runs in the tenant's browser page. Meta checks that exact hostname. Add a tenant hostname when you onboard it. |
| **Valid OAuth Redirect URIs** (Messenger app) | `https://app.fiad.me/` including the final slash | Messenger uses this one fixed platform address for OAuth code exchange across all tenants. |
| **Messenger webhook Callback URL** | The full URL shown in MamePilot Messenger settings, usually `https://app.fiad.me/api/messenger-webhook.php` | Meta sends Messenger events to this server address. It is not the login redirect. |
| **WhatsApp webhook Callback URL** | The full URL shown in MamePilot WhatsApp settings, usually `https://app.fiad.me/api/whatsapp-webhook.php` | Meta sends WhatsApp events to this server address. It is not the login redirect. |

### Do not confuse these addresses

- `app.fiad.me` is the main platform hostname.
- `*.app.fiad.me` describes the tenant naming pattern. Meta recommends absolute hostnames for the JavaScript SDK allowlist, so add each actual tenant hostname there instead of relying on a wildcard.
- A **Valid OAuth Redirect URI** is a full HTTPS address. For Messenger, use exactly `https://app.fiad.me/`. Do not add the webhook URL in this field.
- A **webhook URL** receives messages and other events after the account is connected.

### Messenger setup for many tenant workspaces

The client opens Messenger login from their tenant workspace, so Meta's JavaScript SDK allowlist still needs that tenant hostname. For example, add `shop1.app.fiad.me` for the `shop1` tenant. Repeat this when a new tenant hostname is onboarded. Do not add the HTTPS scheme or trailing slash in this allowlist field.

The OAuth code exchange uses the platform's one fixed address, `https://app.fiad.me/`, no matter which tenant started the login. Add that exact address once to the Messenger app's **Valid OAuth Redirect URIs** field. MamePilot passes it to Meta as the fallback redirect address and uses the same address when it exchanges the returned login code.

The WhatsApp Embedded Signup flow has separate requirements. Follow Meta's WhatsApp instructions for the hostnames where that flow is opened; do not copy Messenger's fixed redirect value into the WhatsApp app unless Meta's WhatsApp instructions call for it.

For a tenant such as `shop1.app.fiad.me`, the Messenger values are:

- JavaScript SDK allowed hostname: `shop1.app.fiad.me`
- Valid OAuth Redirect URI: `https://app.fiad.me/`
- Webhook callback: the fixed Messenger URL shown in MamePilot settings

Meta's [Login Security documentation](https://developers.facebook.com/documentation/facebook-login/security) explains the JavaScript SDK host allowlist and the `fallback_redirect_uri` option for applications with many possible login-page addresses. Meta's [WhatsApp Embedded Signup implementation guide](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation/) describes WhatsApp's separate host and redirect requirements.

## Part 6 — Request production access

The integration can be tried by app-role testers while the apps are in development. To let regular customers use it:

1. Finish the Meta business verification and WhatsApp Tech Provider process.
2. Submit the relevant permissions for Advanced Access through App Review. WhatsApp requires Advanced Access for the two WhatsApp permissions above. Messenger access to customers who do not have a role on the app also requires the relevant Advanced Access approvals.
3. Record a reviewer walkthrough showing the actual client flow: open MamePilot Settings, start the relevant connection, choose the client's own Page or WhatsApp assets, finish authorization, and show the connected status/inbox behavior.
4. Provide reviewer test credentials and assets only through Meta's review submission fields. Ensure the reviewer can reach the deployed MamePilot site and complete the flow.
5. Publish/enable the app for public use as Meta requires, and monitor the developer dashboard for ongoing review or policy tasks.

App Review is separate from Tech Provider access verification. Approval of one does not automatically approve the other. See [Meta App Review](https://developers.facebook.com/docs/resp-plat-initiatives/app-review/introduction/) and [Tech Providers](https://developers.facebook.com/docs/development/release/tech-providers/).

## Part 7 — Save the two apps in MamePilot

Sign in to the MamePilot platform administration area as a Developer, then open **Shared tenant settings > Meta Messaging**.

Fill in the fields as follows:

| MamePilot field | Value to copy from Meta |
| --- | --- |
| Messenger Meta App ID | App ID from **MamePilot Messenger** |
| Messenger Meta App Secret | App Secret from **MamePilot Messenger** |
| Messenger Login for Business configuration ID | Configuration ID created in the Messenger app |
| WhatsApp Meta App ID | App ID from **MamePilot WhatsApp** |
| WhatsApp Meta App Secret | App Secret from **MamePilot WhatsApp** |
| WhatsApp Embedded Signup v4 configuration ID | v4 configuration ID created in the WhatsApp app |
| Webhook verify token | A long, private value chosen by the MamePilot platform operator; enter the same value in both Meta webhook setup screens |
| Graph API version | Use the version currently supported by the deployed integration; the example/default may change as Meta releases new versions |

Save the settings. MamePilot encrypts the app secrets in shared platform settings. The secret fields are blank after save because the platform does not send saved secrets back to the browser. A “Saved” placeholder means the existing secret is retained when you leave the field blank.

**Do not swap the app IDs or configuration IDs.** Messenger login uses the Messenger app ID, secret, and Messenger configuration. WhatsApp signup and its webhook use the WhatsApp app ID, secret, and WhatsApp configuration.

## Part 8 — What a client does in MamePilot

The client needs to be an administrator of the Facebook Page or WhatsApp business assets they intend to share.

### Connect Messenger

1. The client signs in to their own MamePilot workspace.
2. They open **Settings > Messenger** and choose **Connect Facebook Page** (the button wording may vary slightly).
3. Meta opens a secure permission window. The client signs in to the Facebook account that manages the Page.
4. They choose the correct business/Page and approve the requested access.
5. Meta returns them to MamePilot. MamePilot completes the connection and subscribes the Page to supported Messenger events.
6. The client confirms the Page name and connected status in Settings, then sends a test message to that Page from a separate Facebook account.

### Connect WhatsApp

1. The client opens **Settings > WhatsApp** and chooses **Connect WhatsApp**.
2. Meta's Embedded Signup opens. The client signs in to the Facebook account that administers the WhatsApp business assets.
3. They choose or create the correct business portfolio and WhatsApp Business account, then select or add the phone number requested by the flow.
4. They review the access request and approve it.
5. Meta returns the signup result to MamePilot. MamePilot exchanges the temporary authorization code on its server, saves the resulting business connection securely, and subscribes to the WhatsApp account's webhooks.
6. The client confirms that the expected number appears as connected. They then test an inbound message and, where enabled, an outbound reply.

If the client already uses the WhatsApp Business mobile app and wants to keep using that same number in the app, the platform must have configured the specific WhatsApp Business app onboarding/Coexistence flow. Follow the separate [MamePilot Coexistence guide](whatsapp-business-app-coexistence.md); a regular Cloud API signup does not automatically provide Coexistence.

## Part 9 — Test before inviting clients

1. First test with an app-role user and a Facebook Page/business that the MamePilot team controls.
2. Connect Messenger and WhatsApp independently. Confirm each opens the correct Meta-branded flow and returns to the right MamePilot Settings page.
3. Send an inbound test message to the connected Page and WhatsApp number. Confirm it appears in the matching MamePilot inbox.
4. Send a reply from MamePilot and confirm it arrives in the original Messenger/WhatsApp conversation.
5. Check Meta's webhook delivery and app review dashboards for errors.
6. Only after the flow works and production access is approved should you invite client businesses.

## Troubleshooting in plain language

- **“Not available” or permissions are rejected:** the app may still be in Development mode, the tester may not have an app role, or the app may lack Advanced Access/Tech Provider approval for client businesses.
- **Messenger opens but no Page appears:** the Facebook account may not administer the Page, or the Messenger Login configuration/permissions may not include the Page asset selection needed by MamePilot.
- **WhatsApp says connected but no WhatsApp account is returned:** check that the Configuration ID belongs to the WhatsApp app and is a WhatsApp Embedded Signup configuration. A generic business/Page login configuration is not WhatsApp signup.
- **Webhook verification fails:** compare the exact HTTPS callback and verify token saved in Meta and MamePilot. Check that the endpoint is publicly accessible.
- **Webhook signature fails:** make sure the Messenger webhook uses the Messenger app secret and the WhatsApp webhook uses the WhatsApp app secret. Rotating a secret in Meta requires updating the matching MamePilot field.
- **Client can authorize but messages do not arrive:** check app-level webhook subscriptions, the customer's Page/WhatsApp account subscription, approved access, and the Meta webhook delivery log.
- **The client gets a template or messaging error:** WhatsApp may require a business-approved message template outside the allowed customer-service window. Check the WhatsApp Manager and Meta's current messaging policies.

## Important security notes

- App IDs and configuration IDs are identifiers; App Secrets and webhook tokens are private credentials.
- Enter secrets only in MamePilot's Developer settings and Meta's secure dashboard.
- Never ask a client to send MamePilot their Facebook password, WhatsApp code, or access token.
- If a secret is exposed, regenerate it in Meta and update the matching field in MamePilot immediately.
- Give clients only the Meta permissions needed for the feature they are connecting.

