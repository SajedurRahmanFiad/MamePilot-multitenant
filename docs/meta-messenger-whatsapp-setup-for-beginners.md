# Set up Meta messaging for MamePilot

This guide explains how the MamePilot team prepares one combined Meta app and how a business connects its own Facebook Page, Instagram professional account, or WhatsApp Business account from MamePilot Settings. It is written for someone who has not used Meta for Developers before.

> **Use one combined app.** Messenger, Instagram, and WhatsApp can use the same Meta developer app and shared app credentials. Each channel has its own configuration ID. Instagram uses Meta's Unified Login, which lets each client authorize an account owned by their business portfolio. Never paste an app secret into a client-facing screen, chat, source code, or a public document.

## What you are setting up

- **Combined Meta app:** has Messenger, Instagram, and WhatsApp products enabled.
- **Messenger:** a client administrator chooses a Facebook Page and authorizes MamePilot to manage its Messenger conversations.
- **Instagram:** a client administrator signs in with Meta, chooses the business portfolio that owns their Instagram Business or Creator account, and authorizes MamePilot to handle direct messages. A linked Facebook Page is not required.
- **WhatsApp:** Embedded Signup lets a client administrator choose or create a WhatsApp Business account and phone number for MamePilot.
- **MamePilot Settings:** a Developer enters the shared Meta app credentials and the Messenger, Instagram, and WhatsApp configuration IDs once.
- **Meta approval:** connecting in Development mode is for app-role testers. Serving client businesses requires the app to be in Live mode and have Advanced Access/App Review approval for the requested permissions.

Meta renames dashboard sections from time to time. Use the linked Meta documentation as the source of truth if a button label differs.

## Part 1 — Prepare the MamePilot website

Before making the Meta apps, collect these details from the person who manages MamePilot hosting:

1. MamePilot's main deployment address: **`https://app.fiad.me`**.
2. Tenant workspaces use subdomains beneath it, for example **`https://shop1.app.fiad.me`**, **`https://shop2.app.fiad.me`**, and so on. The tenant subdomain is the part that changes; the ending **`.app.fiad.me`** is shared.
3. The exact callback addresses shown in MamePilot's Messenger and WhatsApp settings. In central mode, they are usually `https://app.fiad.me/api/messenger-webhook.php` and `https://app.fiad.me/api/whatsapp-webhook.php`; use the actual platform URLs, including any custom path.
4. A working public privacy policy and business website for the Meta app records.
5. Access to MamePilot Platform Admin, with the Developer permission that allows saving shared platform settings.

The website and both webhook addresses must be publicly reachable over HTTPS. Do not use a computer-only address such as `localhost` for a live Meta configuration.

## Part 2 — Create the combined Meta app

You need a personal Facebook account that is permitted to manage the MamePilot business portfolio. Meta may ask you to create or select a business portfolio during setup.

1. Open [Meta for Developers](https://developers.facebook.com/apps/) and sign in.
2. Choose **Create app**.
3. Create one app for MamePilot. Select a business app/use case that supports Messenger, Instagram, and WhatsApp products. If prompted, connect the MamePilot business portfolio.
4. Complete the app's basic information: contact email, app icon, category, privacy policy URL, and any requested data deletion instructions.
5. In the App Dashboard, note the app's **App ID** and **App Secret** under **App settings > Basic**. Treat the secret like a password. The same app ID and secret are used by all 3 MamePilot channels.
6. Add the people who will test the integration under **App roles** as administrators, developers, or testers. During development, only app-role people can use permissions that have not yet received Advanced Access.

Meta overview: [Create an app](https://developers.facebook.com/docs/development/create-an-app/) and [Facebook Login for Business](https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business/).

## Part 3 — Configure the combined Meta app

This section sets up a client-facing Facebook Page connection. It is separate from WhatsApp onboarding.

### Add Messenger and Login for Business

1. Open the combined MamePilot app in Meta for Developers.
2. Add/configure the Messenger Platform product and Facebook Login for Business. Pick the login method that supports business asset selection; do not use a plain personal Facebook login flow.
3. In **Facebook Login for Business > Settings**, set the website domain and login allowlist as described in [Which MamePilot domain goes in each Meta field?](#which-mamepilot-domain-goes-in-each-meta-field) below. Enable the OAuth and JavaScript SDK options Meta requires for the flow. Save.
4. In **Facebook Login for Business > Configurations**, create a configuration for Messenger Page onboarding. When Meta asks for a configuration type/variation, choose **General**. Give the Messenger configuration a recognizable name, such as **MamePilot Messenger Pages**.
5. Choose **User access token** for the access-token type. MamePilot asks a person who manages the Page to connect it, then uses the returned user authorization to find the selected Page.
6. Under assets, include **Pages**. Select the permissions needed by MamePilot's Messenger inbox: `pages_show_list`, `pages_messaging`, `pages_read_engagement`, and `pages_manage_metadata`. Meta currently lists `business_management` as a dependency for several of these Messenger permissions, so include it if Meta requires it in the configuration. Do not select the WhatsApp Embedded Signup variation or unrelated assets such as ad accounts and catalogs. Meta's configuration builder defines the assets and permissions requested during login; the app must also receive the required access through App Review before ordinary client businesses can use it.
7. Save the configuration and copy its numeric **Configuration ID**. This is the Messenger configuration ID, not the App ID.

### Enable Instagram messages with Unified Login

Unified Login uses Facebook Login for Business to let each client authorize an Instagram professional account owned by their business portfolio. MamePilot uses the shared Meta app credentials and a separate Instagram configuration ID. The client does not give MamePilot their Instagram password, and they do not need to link a Facebook Page.

1. Make sure the app is owned by the MamePilot business portfolio and uses Facebook Login for Business.
2. Open **Use cases > Manage messaging & content on Instagram > Customize > API setup with Unified Login**. If the use case or setup tab is missing, check that the app is owned by a business portfolio and supports Facebook Login for Business.
3. Create an Instagram login configuration. Select a **Business Integration System User** access token and request `instagram_basic` and `instagram_manage_messages`. Avoid ad permissions and extra assets that MamePilot does not use.
4. Set the configuration's **Redirect URL** to `https://app.fiad.me/`, including the final slash. Save the configuration and copy its numeric **Configuration ID** into MamePilot's Instagram Unified Login field in Part 7.
5. Open **Webhooks**, choose the **Instagram** object, and set its callback URL to `https://app.fiad.me/api/messenger-webhook.php`. Enter the shared webhook verify token saved in MamePilot, verify the endpoint, and subscribe to `messages`. Keep the **Page** object configured separately for Messenger.
6. Request Advanced Access/App Review for `instagram_basic` and `instagram_manage_messages`, and switch the app to Live mode before inviting client businesses.

When a client connects, Meta asks them to sign in, choose the business portfolio that owns their Instagram account, select the Business or Creator account, and approve message access. The client needs access to that portfolio. MamePilot subscribes the selected account to its webhook after login. The access token belongs to that client's portfolio and stays on the server.

MamePilot displays Instagram conversations in the Inbox separately from Messenger, with replies and media. AI automation, customer profile controls, reactions, and reply-to-message actions are not available for Instagram conversations yet. See Meta's current [Unified Login setup](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/get-started), [business onboarding](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/business-onboarding), [permissions](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/permissions), and [webhook setup](https://developers.facebook.com/documentation/instagram-platform/webhooks/setup).

Meta documentation: [Facebook Login for Business](https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business/), [Messenger Platform overview](https://developers.facebook.com/documentation/business-messaging/messenger-platform/overview), and [Messenger webhooks](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks).

### Configure the Messenger webhook

1. In the combined app, open **Webhooks** (sometimes listed under Messenger settings).
2. Choose the **Page** object.
3. Enter the exact MamePilot Messenger webhook URL and the shared webhook verify token that the MamePilot Developer will save in Part 7.
4. Subscribe to the message and delivery events needed by the inbox. MamePilot currently processes messages, postbacks, delivery/read receipts, echoes, edits, reactions, referrals, and opt-ins.
5. Complete Meta's verification check and save the webhook.
6. In the Messenger product settings, ensure the Page subscription supports these same events after the client connects. MamePilot subscribes the selected Page during onboarding; the app-level webhook must also be configured to receive them.

Meta expects a public HTTPS webhook and uses the verify token to check that the endpoint belongs to your service. MamePilot checks incoming webhook signatures using the combined app secret.

## Part 4 — Complete WhatsApp Tech Provider onboarding

**Tech Provider status is a Meta approval, not a MamePilot setting.** It allows an app/business to access business assets belonging to client businesses. It does not replace the separate App Review/Advanced Access step.

1. Open the combined MamePilot app and select its WhatsApp use case.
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

1. Open the combined MamePilot app in Meta for Developers.
2. Confirm that the app has completed Tech Provider onboarding or is proceeding through the approved onboarding track.
3. Open **Facebook Login for Business > Settings**. Set the website domain and login allowlist as described below. Enable the settings required by the current Embedded Signup documentation, including OAuth login, web OAuth, HTTPS, strict redirect matching, embedded browser login, and JavaScript SDK login, where shown.
4. Open **Facebook Login for Business > Configurations** and choose **Create from template**.
5. Select **WhatsApp Embedded Signup Configuration With 60 Expiration Token** if that template is available. Otherwise create a configuration and explicitly choose the **WhatsApp Embedded Signup** variation. For current v4, select **Embedded Signup** and add the **Cloud API** product. Use WhatsApp's business-app onboarding option only if you want clients to connect an existing WhatsApp Business mobile-app number (Coexistence); that option has extra eligibility and phone confirmation steps.
6. Keep the selection limited to WhatsApp assets and permissions needed for the service. For Cloud API, Meta lists the WhatsApp account/Messaging account assets and `whatsapp_business_management` plus `whatsapp_business_messaging` as required permissions. Do not add catalogs, ad accounts, or Pages unless MamePilot is intentionally offering those features in this flow.
7. Save the configuration and copy its **Configuration ID**. Check that the configuration is v4 and belongs to the combined MamePilot app.
8. Open the app's **Webhooks** settings. Use the WhatsApp callback URL from Part 1, the same verify token intended for MamePilot, and subscribe at minimum to `account_update` plus the message and status events the integration uses. The WhatsApp webhook must be subscribed to the client's Messaging account after signup; MamePilot performs the account subscription when the onboarding data is returned.
9. Confirm the combined app has a working webhook endpoint, valid TLS certificate, and the phone/number registration and message handling required by Meta before requesting review.

Meta's current v4 guide says v2 and v3 reached their deprecation date on **October 15, 2026**. Use v4 for new setup. The guide also requires Tech Provider/Solution Partner status, a valid SSL certificate, and the `account_update` webhook for customer onboarding. As of this guide's check, Meta lists Graph API **v27.0** as the latest version; check Meta's changelog before future upgrades.

References: [Embedded Signup implementation](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation/), [Embedded Signup v4](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/version-4/), [Embedded Signup versions](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/versions/), and [Onboarding customers as a Tech Provider](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-customers-as-a-tech-provider/).

## Which MamePilot domain goes in each Meta field?

MamePilot's platform address is **`app.fiad.me`**. Each customer has a workspace address such as **`shop1.app.fiad.me`**. These addresses are used in different Meta settings, so use the right one for each field.

| Meta field | MamePilot value | Why |
| --- | --- | --- |
| **App Domains** (App settings > Basic) | `app.fiad.me` | This is the parent domain of MamePilot. Do not add a customer's workspace here. |
| **Allowed Domains for the JavaScript SDK** (Facebook Login for Business > Settings) | `app.fiad.me` plus each tenant hostname that opens Messenger login, such as `shop1.app.fiad.me`. Enter hostname only, without `https://` or `/`. | The login button runs in the tenant's browser page. Meta checks that exact hostname. Add a tenant hostname when you onboard it. |
| **Login redirect URL** (each Facebook Login for Business configuration) | `https://app.fiad.me/` including the final slash | This one fixed platform address receives login results for every tenant. Add it to the Instagram Unified Login configuration and the Messenger configuration where requested. |
| **Messenger and Instagram webhook Callback URL** | `https://app.fiad.me/api/messenger-webhook.php` | Meta sends Messenger and Instagram events to this server address. It is not the login redirect. |
| **WhatsApp webhook Callback URL** | The full URL shown in MamePilot WhatsApp settings, usually `https://app.fiad.me/api/whatsapp-webhook.php` | Meta sends WhatsApp events to this server address. It is not the login redirect. |

### Do not confuse these addresses

- `app.fiad.me` is the main platform hostname.
- `*.app.fiad.me` describes the tenant naming pattern. Meta recommends absolute hostnames for the JavaScript SDK allowlist, so add each actual tenant hostname there instead of relying on a wildcard.
- A **Valid OAuth Redirect URI** is a full HTTPS address. For Messenger, use exactly `https://app.fiad.me/`. Do not add the webhook URL in this field.
- Instagram Unified Login uses exactly `https://app.fiad.me/`, configured in the selected Unified Login configuration. It is not the webhook callback.
- A **webhook URL** receives messages and other events after the account is connected.

### Messenger setup for many tenant workspaces

The client opens Messenger login from their tenant workspace, so Meta's JavaScript SDK allowlist still needs that tenant hostname. For example, add `shop1.app.fiad.me` for the `shop1` tenant. Repeat this when a new tenant hostname is onboarded. Do not add the HTTPS scheme or trailing slash in this allowlist field.

The OAuth code exchange uses the platform's one fixed address, `https://app.fiad.me/`, no matter which tenant started the login. Use that exact address as the redirect URL in the Messenger and Instagram Unified Login configurations. Each tenant returns to the same platform page, which safely relays the result to the workspace that started the connection.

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

## Part 7 — Save the shared app in MamePilot

Sign in to the MamePilot platform administration area as a Developer, then open **Shared tenant settings > Meta Messaging**.

Fill in the fields as follows:

| MamePilot field | Value to copy from Meta |
| --- | --- |
| Meta App ID | App ID from the combined MamePilot app |
| Meta App Secret | App Secret from the combined MamePilot app |
| Messenger Login for Business configuration ID | Configuration ID created for Messenger Page onboarding |
| WhatsApp Embedded Signup v4 configuration ID | v4 configuration ID created for WhatsApp Embedded Signup |
| Instagram Unified Login configuration ID | Configuration ID created under Instagram > API setup with Unified Login |
| Webhook verify token | A long, private value chosen by the MamePilot platform operator; enter the same value in each Meta webhook setup screen |
| Graph API version | Use the version currently supported by the deployed integration; the example/default may change as Meta releases new versions |

Save the settings. MamePilot encrypts the app secrets in shared platform settings. The secret fields are blank after save because the platform does not send saved secrets back to the browser. A “Saved” placeholder means the existing secret is retained when you leave the field blank.

**Do not confuse configuration IDs with app IDs.** Each channel uses a separate configuration ID, but all 3 can use the same Meta app ID and app secret. Instagram Unified Login uses the shared app credentials, not separate Instagram product credentials.

The Instagram configuration should request `instagram_basic` and `instagram_manage_messages`, and use a Business Integration System User access token. Set the token expiration according to your operations policy. Meta's default for this token type is never-expiring; if you choose an expiration, the client will need to reconnect when it expires. Clients need access to the business portfolio that owns their Instagram professional account. For client businesses outside your own app roles, the app must be in Live mode with Advanced Access approval for the requested permissions.

## Part 8 — What a client does in MamePilot

The client needs access to the Facebook Page or WhatsApp business assets they intend to share. For Instagram, the client must have access to the business portfolio that owns the professional account and select that portfolio during Meta's login steps. The client does not need to give MamePilot an Instagram password or connect a Facebook Page.

### Connect Messenger

1. The client signs in to their own MamePilot workspace.
2. They open **Settings > Messenger** and choose **Connect Facebook Page** (the button wording may vary slightly).
3. Meta opens a secure permission window. The client signs in to the Facebook account that manages the Page.
4. They choose the correct business/Page and approve the requested access.
5. Meta returns them to MamePilot. MamePilot completes the connection and subscribes the Page to supported Messenger events.
6. The client confirms the Page name and connected status in Settings, then sends a test message to that Page from a separate Facebook account.

### Connect Instagram

1. The client opens **Settings > Connections** and chooses **Connect Instagram**.
2. Instagram opens its secure account authorization page. The client signs into the Business or Creator account they want to connect and approves the requested message access.
3. MamePilot completes the connection using the fixed redirect URI `https://app.fiad.me/`. The Instagram account does not need to be linked to a Facebook Page.
4. The client confirms that the Instagram account appears as connected, then sends a direct message to it from another Instagram account and checks the Instagram tab in the shared Inbox.

### Connect WhatsApp

1. The client opens **Settings > WhatsApp** and chooses **Connect WhatsApp**.
2. Meta's Embedded Signup opens. The client signs in to the Facebook account that administers the WhatsApp business assets.
3. They choose or create the correct business portfolio and WhatsApp Business account, then select or add the phone number requested by the flow.
4. They review the access request and approve it.
5. Meta returns the signup result to MamePilot. MamePilot exchanges the temporary authorization code on its server, saves the resulting business connection securely, and subscribes to the WhatsApp account's webhooks.
6. The client confirms that the expected number appears as connected. They then test an inbound message and, where enabled, an outbound reply.

If the client already uses the WhatsApp Business mobile app and wants to keep using that same number in the app, the platform must have configured the specific WhatsApp Business app onboarding/Coexistence flow. Follow the separate [MamePilot Coexistence guide](whatsapp-business-app-coexistence.md); a regular Cloud API signup does not automatically provide Coexistence.

## Part 9 — Test before inviting clients

1. First test with an app-role user and Facebook Page, Instagram professional account, and WhatsApp business assets that the MamePilot team controls.
2. Connect Messenger, Instagram, and WhatsApp independently. Confirm each opens the correct Meta or Instagram authorization flow and returns to MamePilot.
3. Send an inbound test message to each connected channel. Confirm it appears in the matching MamePilot inbox tab.
4. Send a reply from MamePilot and confirm it arrives in the original conversation.
5. Check Meta's webhook delivery and app review dashboards for errors.
6. Only after the flow works and production access is approved should you invite client businesses.

## Troubleshooting in plain language

- **“Not available” or permissions are rejected:** the app may still be in Development mode, the tester may not have an app role, or the app may lack Advanced Access/Tech Provider approval for client businesses.
- **Messenger opens but no Page appears:** the Facebook account may not administer the Page, or the Messenger Login configuration/permissions may not include the Page asset selection needed by MamePilot.
- **Instagram login does not show the account:** confirm the selected business portfolio owns the Instagram Business or Creator account and the person signing in can access that portfolio. The app must use the Instagram Unified Login configuration, with `instagram_basic` and `instagram_manage_messages` permissions.
- **Instagram login succeeds but the account is not connected:** confirm the configuration belongs to the same Meta app ID saved in MamePilot and uses `https://app.fiad.me/` as its redirect URL. Check that the selected configuration requests a Business Integration System User token and includes the Instagram account.
- **WhatsApp says connected but no WhatsApp account is returned:** check that the Configuration ID belongs to the combined app and is a WhatsApp Embedded Signup configuration. A generic business/Page login configuration is not WhatsApp signup.
- **Webhook verification fails:** compare the exact HTTPS callback and verify token saved in Meta and MamePilot. Check that the endpoint is publicly accessible.
- **Webhook signature fails:** make sure the shared app secret and verify token in MamePilot match the combined Meta app.
- **Client can authorize but messages do not arrive:** check app-level webhook subscriptions, the customer's Page/WhatsApp account subscription, approved access, and the Meta webhook delivery log.
- **The client gets a template or messaging error:** WhatsApp may require a business-approved message template outside the allowed customer-service window. Check the WhatsApp Manager and Meta's current messaging policies.

## Important security notes

- App IDs and configuration IDs are identifiers; App Secrets and webhook tokens are private credentials.
- Enter secrets only in MamePilot's Developer settings and Meta's secure dashboard.
- Never ask a client to send MamePilot their Facebook password, WhatsApp code, or access token.
- If a secret is exposed, regenerate it in Meta and update the matching field in MamePilot immediately.
- Give clients only the Meta permissions needed for the feature they are connecting.

