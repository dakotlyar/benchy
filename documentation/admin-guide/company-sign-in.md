# Let people sign in with the company account (SSO)

Benchy's server can offer a **Sign in with ...** button on its log-in page, so that people use the account they already have at work instead of a second password. This page is for the server administrators who set that up. It works with any identity provider that speaks OpenID Connect (the standard sign-in protocol that Keycloak, Microsoft Entra ID, Authentik, Google Workspace and most others offer), and it is done entirely in the browser: you never need a terminal on the server. It covers server release **0.21.0**. The worked example uses Keycloak. If you only want to know what your users will see, read [Signing in with the company button](../user-guide/phoromatic-server.md#signing-in-with-the-company-button) in the user guide.

Passwords keep working next to the button. Nothing here replaces them, and root always signs in with its password.

## What you need

- **Benchy's built-in HTTPS turned on**, and the settings page opened over it. The setup in [Set up a Phoromatic server](new-server.md) does this. If it is off, saving with the button switched on is refused with "Company sign-in needs HTTPS. Turn on HTTPS first and open this page over it."
- A server administrator login. Root can do all of it too. Root finds the section on **Admin Config** instead of **Server settings**.
- An administrator's rights at the identity provider, to register Benchy there.
- The server must be able to reach the provider over HTTPS. Benchy contacts the provider only when you check it and when someone signs in.
- Your own Benchy password, which Benchy asks for when you save.

## How it fits together

You register Benchy at the provider as an application and get a client ID and a client secret. You give those, and the provider's address, to Benchy. When someone presses the button, their browser goes to the provider, they sign in there, and the provider sends them back to Benchy with proof of who they are. Benchy then has to decide which Benchy user that is. There are two ways it learns this, covered in [Linking people to Benchy users](#linking-people-to-benchy-users) below.

## Set it up

1. Sign in as a server administrator and open **Server settings** in the **Server** row. Scroll to **Company sign-in (SSO)**. It carries a pill that reads **Off**.
2. Copy the redirect address shown under step 1. It looks like `https://<address>/sso.php`. If the page shows `https://HOST`, fill in **Address people use** first and save; the address is built from it.
3. At your provider, register Benchy as a web application (see the provider notes below), using exactly that redirect address. Note the client ID and client secret.
4. Back in Benchy, fill in the fields under step 2.

   | Field | What to put in it |
   |---|---|
   | **Address people use** | `https://host` or `https://host:port`: the name people type in their browser, port included when it is not 443. It must be the same name as in the redirect address. |
   | **Button name** | What the button should say after "Sign in with", up to 40 characters, such as `Keycloak` or the company name. Left empty, the button says "your company account". |
   | **Issuer URL** | The provider's own address for this sign-in realm or tenant. See the provider notes. It must be an `https` address with no user name, query or fragment. |
   | **Client ID** | From the provider. |
   | **Client secret** | From the provider. Benchy never shows it again; the page says "Saved. Leave empty to keep it." |
   | **Your Benchy password** | Needed to save. |

5. If the provider's certificate comes from a private certificate authority, open **Provider uses a private CA: paste its certificate (PEM)** and paste it. See [A private CA](#a-private-ca).
6. Leave **Show the button on the login page** unticked for now and press **Save**. The page says "Saved. Company sign-in is off. Use Check connection and Try a sign-in, then tick the box to turn it on."
7. Press **Check connection**, then **Try a sign-in**. See [Check and Try](#check-and-try).
8. When both work, tick **Show the button on the login page**, type your password and press **Save** again. The pill changes to **On** and the button appears on the log-in page.

When you save with the box ticked, Benchy checks the connection first. If it fails and company sign-in was off, the settings are saved but it stays off, and the page says "Saved, but company sign-in stays off." with the reason. If it fails while company sign-in is already on, nothing is saved at all, so people can keep signing in with the settings that work now; the page says "Not saved." and tells you so.

If you change the issuer URL or the CA certificate, Benchy asks you to type the client secret again ("Type the client secret again: the issuer URL or the CA certificate changed."). That stops a stolen session from sending the saved secret somewhere else.

## Keycloak, step by step

These are the settings that were tested with Keycloak 26.8.2. Other versions look different but have the same options.

1. In the Keycloak admin console, choose the realm you want people to come from. The tests used a realm called `benchy`. Your issuer URL is then `https://<keycloak>/realms/benchy`, with your own Keycloak address.
2. Under **Clients**, create a client. The client type is **OpenID Connect** and the client ID is whatever you like; the tests used `benchy`.
3. Turn **Client authentication** on. That gives the client a secret.
4. Under authentication flow, leave **Standard flow** on, and turn **Direct access grants**, **Implicit flow** and **Service accounts roles** off.
5. Under **Valid redirect URIs**, enter exactly the address Benchy shows: `https://<address>/sso.php`.
6. Save. On the **Credentials** tab, copy the **Client secret**.
7. Leave the client scopes at their defaults. No extra mappers are needed.
8. In Benchy, enter the issuer URL, the client ID and the client secret as above.

Keycloak lets you mark each user's email as verified. Benchy links by email only when the provider says the email is verified, so if you want email linking for a user, check that **Email verified** is on for that user in Keycloak. Otherwise they use Connect.

## Microsoft Entra ID and Authentik

We have not tested these two against the real products. The notes come from Benchy's own checks and from the vendors' documentation, so read the vendor's current pages as well.

**Entra ID.** Register Benchy as a web application with the redirect address from Benchy. Use your own tenant's address as the issuer, in the form `https://login.microsoftonline.com/<tenant-id>/v2.0`, never the shared `common` or `organizations` addresses: Benchy will say "The provider calls itself something else. For Entra ID use your tenant's own address, not "common"." Entra does not say that an email is verified, so Benchy will not link people to Benchy users by email. Everyone uses Connect.

**Authentik.** Create an OAuth2/OpenID provider and an application for Benchy, with the redirect address from Benchy and a **signing key** chosen on the provider. Without one, Benchy says "The provider has no RS256 signing key. In Authentik, choose a signing key on the provider." The issuer URL is the one Authentik shows for the application, normally `https://<authentik>/application/o/<application-slug>/`. Since version 2025.10, Authentik does not mark emails as verified by default, so unless you change that, people use Connect.

For any other provider, Benchy needs three things: an OpenID Connect discovery document at the issuer's address, signing with RS256 and a key of at least 2048 bits, and PKCE with S256. If one is missing, Check connection says which.

## Check and Try

Both buttons use the settings as saved, whether company sign-in is on or off. Save first.

**Check connection** asks the provider for its sign-in configuration and signing keys. When it works you see "Connected. Found the provider's sign-in address and 1 signing key. Now try a sign-in." When it does not, the message names the cause and what to do:

| Message | What to do |
|---|---|
| Could not reach ... within 5 seconds. Check the address, and that this server may connect to it. | The address is wrong, or the server has no route or firewall rule to the provider. |
| ...'s certificate isn't trusted by this server. If it comes from a private CA, paste that CA's certificate below. | See [A private CA](#a-private-ca). |
| That address has no OpenID Connect configuration. Check the issuer URL. | The issuer URL is wrong. For Keycloak it ends with `/realms/` and the realm name. |
| The provider calls itself something else. ... | The issuer you typed is not the one the provider uses. |
| The provider has no RS256 signing key. ... | Choose a signing key at the provider. |
| The provider doesn't offer PKCE (S256), which Benchy needs for every sign-in. | Turn PKCE on at the provider, or use another provider. |
| Save the issuer, client ID, client secret and address first: Check connection uses what is saved. | Fill in and save the form. |

**Try a sign-in** is the real test. It sends you through the provider's whole sign-in, which proves the client secret and the redirect address as well. It signs nobody in and links nothing. When you come back, a box shows what the provider sent (the subject, the email, and whether the email is verified) and what a real sign-in would do for you, for example "Signing in with this account would open the Benchy user ..." or "This would be refused: ...", with the reason. Try it with an ordinary person's provider account as well as your own, to see how each will be linked.

If Try fails, the message names the reason, such as "The provider refused the client ID or secret (the secret may be wrong or expired)" or "The clocks of this server and the provider differ too much". A **Last problem** line under the buttons keeps the most recent failure and when it happened.

## A private CA

If your Keycloak, or any provider inside the company, uses a certificate from the company's own certificate authority (CA), Benchy does not trust it at first and Check connection says so. Open **Provider uses a private CA: paste its certificate (PEM)**; it opens by itself when the check fails for this reason. Paste the CA's certificate, the text that starts `-----BEGIN CERTIFICATE-----`, and save. Paste certificates only, never a private key.

Benchy adds it to the certificates it already trusts, and uses it only for requests to the provider: not for updates, GitHub or anything else. After saving, the page shows the certificate's name, its expiry date and its SHA-256 fingerprint, so you can compare them with the CA you meant. **Remove the saved certificate** takes it out again. Replace it before that date, or company sign-in stops working. Remember to type the client secret again whenever you change the certificate.

## Linking people to Benchy users

Benchy never creates a user from a sign-in. Every person needs a Benchy user already, and a sign-in only has to find which one. It does that in one of two ways.

**Connect.** The person signs in to Benchy with their password, opens **Account** then **Password**, finds **Company sign-in**, types their Benchy password and presses **Connect ...** (the button carries your button name). They sign in at the provider, come back to a page that says "Connect (their email) at (provider) to your Benchy user (name)?", and press **Connect** to confirm. From then on the button opens that Benchy user. This always works, and it is the only way for providers that do not confirm emails.

**Verified email.** A person who has no link yet and presses the button for the first time is linked automatically if all of these are true: the provider says their email is verified, exactly one Benchy user has that email address (capitals do not matter), that user is not turned off, and that user is not a server administrator. The link is made once, and from then on the person is recognized by the provider's own account identifier, not by email, so an email change at the provider does not move it. If the Benchy user's email is missing or different from the provider's, use Connect.

Email linking relies on the email addresses entered on the Benchy side being right. Look at them before you rely on this rule.

**Server administrators link through Connect only.** Email linking never signs in a server administrator, because an email address is a weaker proof than being signed in already. A server administrator signs in with their password, uses Connect once, and from then on the button works for them. Try says "... is a server administrator. Server administrators link through Connect only."

A provider account can be linked to one Benchy user, and a Benchy user to one account at the provider. Connect refuses an account that already belongs to another Benchy user: "That ... account is already linked to another Benchy user. Nothing was changed."

### See and remove links

**Server users** in the **Server** row has a **Company sign-in** column once company sign-in is on, or any link exists. Each row says "Not connected", or how the person is linked (their email, **by Connect** or **by email**, and the date), with an **Unlink** button. Unlinking does not sign anyone out. If the person's verified email still matches, their next sign-in links them again, so to keep someone out, use **Turn off** (below), not **Unlink**.

## Turn it on, and off

To turn the button off for everybody, press **Turn off company sign-in** at the bottom of the section. It needs no password and it does not contact the provider, so it works even when the provider is down or the settings are broken. An old bookmark to the sign-in then shows "Company sign-in is off. Use your Benchy password." Passwords are unaffected. The settings are kept, so ticking the box again later brings it back. Every change is written to the server audit as `sso_settings_set`, listing which fields changed and never their values. Links, and people being linked, are recorded as `sso_user_linked` and `sso_user_unlinked`, and sign-in failures as `sso_sign_in_failed`.

## When someone leaves

Turning someone off at the provider does **not** turn off their Benchy password. They can still sign in with it. When someone leaves, open **Server users** and press **Turn off** next to them as well. That stops both ways of signing in, and ends a session they already have at its next click.

An SSO sign-in lasts 12 hours, and activity does not extend it. After that the person signs in again at the provider. If someone is disabled at the provider while signed in, they can stay in Benchy until their 12 hours end, unless you turn them off in Benchy.

## Setting a password resets the link

Setting a new password for someone on **Server users** removes their company sign-in link. That is not a lock-out: if their email at the provider is verified and matches, the next company sign-in links them again. Setting a password now asks for your own password too: type it in the **Your own password** box before pressing **Set password**. To stop someone getting in, use **Turn off**.

## When the provider is down

People can always use their Benchy password. Benchy remembers a working provider's address for ten minutes, and a failed one for 30 seconds, so a button pressed soon after an outage begins can still send the browser toward the provider. The browser then shows **its own** error page ("can't reach this site" or similar), not a Benchy page. Tell people to go back and use their Benchy password. A little later the button says "... can't be reached right now. Use your Benchy password, or try again later."

If it is the provider that is wrong, not down, fix it in the settings, or press **Turn off company sign-in** while you sort it out. Root, whose password sign-in is never touched, can do this too.

## Limits

- It needs Benchy's built-in HTTPS. Putting another proxy in front with Benchy's HTTPS off is not supported.
- One provider at a time.
- The button works from the saved address only. Someone who reached Benchy by another name, or by IP address, is sent to the saved address to sign in. Connect and Try ask you to open the page at the saved address first.
- Root has no company sign-in and cannot be connected: "The root login can't be connected. Sign in as a user to connect."
- Benchy reads only the email, name and account identifier from the provider. Levels, accounts and groups still come from Benchy; the provider does not set them.
- Ten failed sign-ins from one address within five minutes block the button for that address for a few minutes. The message is "Too many failed sign-ins from this address. Try again in a few minutes, or use your Benchy password." Password log-in is not touched by this count.
