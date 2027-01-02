<div align="center">

<h1>Cloudflare SaaS Auto Onboarding Panel</h1>

<p>Custom hostnames · DNS records · TXT validation · Preferred entries · Origin management</p>

[![Docker installation checks](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml/badge.svg?branch=main&style=flat-square)](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white)](docs/DEPLOYMENT.md)
[![MySQL 8.0+](https://img.shields.io/badge/MySQL-8.0%2B-4479A1?style=flat-square&logo=mysql&logoColor=white)](docs/DEPLOYMENT.md)
[![SQLite 3.38+](https://img.shields.io/badge/SQLite-3.38%2B-003B57?style=flat-square&logo=sqlite&logoColor=white)](docs/DEPLOYMENT.md)
[![License: AGPL-3.0-only](https://img.shields.io/badge/License-AGPL--3.0--only-2f6f54?style=flat-square)](LICENSE)

[简体中文](README.md) · **English**

[Screenshots](#preview) · [Features](#features) · [Quick start](#quick-start) · [Upgrade](#upgrade) · [Usage](#usage) · [Documentation](#docs) · [License](#license)

</div>

A PHP panel for Cloudflare for SaaS. Manage custom hostnames, DNS records, TXT validation, entry hostnames, and origin settings in one place. New installations can use MySQL or SQLite.

> [!IMPORTANT]
> **[0.1.0-beta.69](CHANGELOG.md)** If an origin switch stops with verification pending, review the live origin and SNI in domain details. When both still match the original values, choose **Review and write again** or **Abandon change**. If the target is already live, use **Read-only retry**. Abandoning keeps the original configuration, resources created during preflight and audit history.

<a id="preview"></a>

## Screenshots

Manage records by zone. Preview edits, deletions, and mode changes before submitting them.

![English interface and DNS management using isolated example data](docs/images/multilingual-dns.jpg)

<details>
<summary>More screenshots: accounts, records, zones, and existing SaaS</summary>

#### Existing DNS records and mode changes

![Edit, delete, select, and switch existing DNS records; isolated test data](docs/images/original-dns-actions.jpg)

#### Account and zone selection

![Select all accounts or a specific account; isolated test data](docs/images/account-source-filter.jpg)

#### Create a DNS record

![Create a record with an origin IP and a preferred IP group; local test data](docs/images/entry-alias-record.jpg)

#### Zone and record overview

![Manage records by zone; local demo data](docs/images/clean-overview.jpg)

#### Discover existing SaaS

![Existing SaaS associations; simulated local data](docs/images/saas-inventory.jpg)

</details>

<a id="features"></a>

## Features

[OpenAPI 3.1.1](public/openapi.json) describes all 21 public operations. Download the file or open `/openapi.json` on your installation, import it into Swagger / Postman, set your panel base URL, and authorize with a scoped panel API key.


| Capability | What it does |
| --- | --- |
| **Zone creation** | Add a zone through the Cloudflare API, discover target accounts, show assigned nameservers, and reconcile duplicate or uncertain requests. |
| **DNS management** | Load all DNS record types by zone; edit, delete, and process existing records in batches. |
| **Three routing modes** | DNS-only, proxied, and preferred. Preview differences before queuing changes. |
| **SaaS onboarding** | Create custom hostnames, configure routing and origins, handle TXT validation, and clean up temporary records created by the panel. |
| **Preferred entries and independent origins** | Use a preferred CNAME or 1–10 IPv4 / IPv6 addresses, with an origin IP or CNAME for each business record. |
| **Existing resource adoption** | Discover SaaS hostnames, certificate status, and DNS chains; confirm associations before adoption. |
| **Batch operations and migration** | Process up to 50 records per batch; import or export all configuration or a single zone as JSON. |
| **Tasks and change history** | Background execution, retries, diagnostics, snapshots, rollback, and audit logs. |
| **Deployment and integration** | Docker Compose, a Web installer, administrator sign-in, and a scoped public API. |
| **Chinese and English** | Language selection on installation, sign-in, and console pages; system labels and errors are translated while user data is preserved. |

<details>
<summary>Additional capabilities and operating limits</summary>

- Manage existing A, AAAA, CNAME, TXT, MX, CAA, SRV, and other Cloudflare record types. A / AAAA / CNAME support mode switching; DNS changes are applied only after confirmation.
- Share account and zone selection between the overview and records page. “All accounts” groups zones by account. Search matches zone names within the current account filter and ignores case and surrounding spaces. Switching accounts clears the previous batch selection.
- The browser stores only the selected account ID, separately for each installation and signed-in user. Select “All accounts” to clear the preference. If local storage is blocked, the filter works for the current page only.
- Disable an account to keep its local data. Before removal, resolve its dependencies and wait for pending DNS tasks to finish. Removal clears finished DNS task details, including failures that could be retried manually. Other accounts keep their zones and DNS snapshots. Removing the selected account resets the filter to “All accounts”.
- **Clean up local history** defaults to deleted accounts. Other scopes cover unused origins, retired entry names and cached records with confirmed deletion receipts, or snapshots of unavailable zones without dependencies. Synchronize again after authorization returns to restore hidden zones.
- Removing a domain from management keeps the DNS record and its origin. If you later delete the matching original DNS record through the panel, the panel archives the automatic origin once it confirms that no other routes or dependencies remain. Deleting an unused entry frees its name if it was only selected for retired DNS-only or proxied records and never deployed. You can recreate the hostname with the same origin prefix and a different IP.
- Removing a business domain or deleting an entry configuration leaves shared DNS in place. To retire an entry, first remove its configuration, then delete its records from the DNS list for the entry’s zone. For an IP group, include every A and AAAA record. Once all deletions are verified, you can reuse the name for a new entry or a business record.
- The preferred entry list checks direct CNAME targets against synchronized DNS and compares deployed entries with the records saved at deployment. Missing addresses, changed IDs and incomplete IP pools are flagged. External targets, ambiguous zones and snapshots older than 24 hours are unverified. HTTPS checks remain separate.
- Use **Preview unused resources** on the entry page to review missing targets left by earlier DNS deletions. Sync the target and entry zones first. Review all proposed actions before confirming. Saving an entry invalidates earlier receipts, even if you switch its target back. A new entry cannot inherit a receipt by reusing a name. Receipts from beta.37 and earlier lack a revision, so cleanup skips those entries. You can remove them manually after review. Seeing an A, AAAA or CNAME at the target again during sync also invalidates older receipts.
- If you see **DNS sync incomplete**, open the affected zone and choose **Sync all DNS**. The panel waits one second before the first retry and two seconds before the second. If both retries fail, it stops. Preview cleanup again after a successful sync. Other zones remain eligible for cleanup.
- HTTPS checks allow 3 to 30 seconds per address and default to 12 seconds. After a short retry without a response, a switch normally waits 20 seconds and then checks DNS, the origin and HTTPS again. Domain details retain the last 32 attempts and any available CF-Ray IDs.
- To review older reservations, sync the entry’s zone and preview **Unused entries and origins, stale DNS and recheck receipts**. The panel retains names for external records, incomplete deletion evidence, stale snapshots, remaining dependencies and replacement records. Cleanup is local and preserves the audit log.
- For old scans and completed tasks, keep the last 7, 30 (default) or 90 days. The latest valid scan for each zone, failed tasks, rollback data, audit logs and duplicate write protection are retained. The five-minute preview expires if the scope or reviewed data changes. Cleanup is local and permanent and requires confirmation.
- Business DNS, SaaS, and entry DNS may use different accounts. Ordinary DNS management remains available when a business zone has no SaaS fallback origin.
- Select records across pages within one zone. Validate versions, pending tasks, and ownership per item; failures do not block other items. Submissions support idempotency and batch auditing.
- Save reusable origin presets, check paths, expected HTTP statuses, and response keywords. Editing a preset does not automatically change existing domains.
- Protect referenced presets from deletion; support configuration disabling, task cancellation, failure recovery, explicit removal modes, and filtered or paginated audit logs.
- Distinguish desired configuration from applied snapshots. Record TXT creation, validation, cleanup, retries, and failures; clean up only temporary records owned by the panel.

</details>

Cloudflare is the only implemented DNS provider. DNSPod and other providers are future work. Entry targets and real origins are independent settings; the project does not supply a public preferred entry service.

<a id="quick-start"></a>

## Quick start

The pull commands below require a published tag. Check [GitHub Releases](https://github.com/Sigusama/cloudflare-saas-panel/releases) or [build from source](docs/DEPLOYMENT.md#local-build) if the tag is pending.

Use Docker with Linux amd64 containers and Compose 2.20.0 or later. For an existing deployment, read the [upgrade instructions](#upgrade) first. For a new installation, download [compose.yaml](https://raw.githubusercontent.com/Sigusama/cloudflare-saas-panel/v0.1.0-beta.69/compose.yaml) and choose one database below. The first run pulls the public GHCR image and creates `.env`. Existing files are preserved.

```sh
mkdir cloudflare-saas-panel && cd cloudflare-saas-panel
curl -fsSLO https://raw.githubusercontent.com/Sigusama/cloudflare-saas-panel/v0.1.0-beta.69/compose.yaml
```

### SQLite (default)

```sh
docker compose up -d --wait
docker compose logs web
```

Web and worker share the local `./data` directory containing the database, application key and installation settings. MySQL stays disabled.

### MySQL

Run the first command once before starting the services. It enables MySQL and generates separate application and root passwords. For later starts, use `docker compose up -d --wait`.

```sh
docker compose run --rm init mysql
docker compose up -d --wait
docker compose logs web
```

### Finish installation

Copy the one-time token from the Web logs, open `http://localhost:8080/install` and enter the site URL and administrator details. On a remote server, replace `localhost` with its address. For MySQL use host `db` and the `MYSQL_PASSWORD` value from `.env`. Keep the file and installation logs private.

<a id="upgrade"></a>

## Upgrade and keep your data

Upgrades from beta.58 through beta.65 require no new database migration. Upgrading from beta.57 adds an audit link table and indexes with SQLite migration 004 or MySQL migration 013. MySQL needs permission to create the table and reference `audit_logs`. Upgrades from beta.55 also require SQLite migration 003 or MySQL migration 012 with ALTER privileges. Let in-flight writes finish, run `docker compose stop worker web`, and back up the data before updating both services. Keep your original project name, data mounts and `.env`. Docker runs migrations when the Web service starts. Large audit histories may take longer to index. Manual installations should run `php bin/console.php upgrade:check`, `php bin/console.php migrate`, then `php bin/console.php check`.

If error 9207 stopped an automatic rollback, retry the existing task after the upgrade. A completed rollback restores the previous DNS records. The switch remains unsuccessful and its original cause appears in domain details.

Older approvals carry a single revision for both destination edits and activation changes. If the recorded revision is missing or has already changed at upgrade time, preview and confirm the switch again. Use the managed record if the panel has already prepared it. Review any previous cloud writes and rollback results first. A new confirmation preserves the earlier error and audit history.

Retry an unresolved DNS deletion from its original task. The panel keeps previous audit events and checks the original record ID. If the record still exists, sync DNS and review a new preview before deleting it. After upgrading, sync all DNS records in both the entry and target zones before previewing cleanup again.

Back up `.env`, the Compose file and your data. Keep the original directory, project name and storage paths. When adopting the unified file from a previous release, replace the service definition with the new `compose.yaml` in the same directory.

- **SQLite** Stop Web and worker before backing up the entire `./data` directory or your custom `PANEL_DATA_DIR`. The previous `PANEL_SQLITE_IMAGE` setting still works if `PANEL_IMAGE` is unset.
- **MySQL** Back up the database and private configuration. For the previous default volumes, keep your original passwords and add both `COMPOSE_PROFILES=mysql` and `PANEL_DATA_DIR=panel_storage` to the existing `.env` before the first start. Avoid `docker compose down -v`, which deletes volumes.

Use the updated `compose.yaml` and set `PANEL_IMAGE=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69` and `PANEL_REQUIRE_INSTALLED=1` in the original `.env`. Use this flag only on existing installations so a missing storage mount stops the upgrade.

```sh
docker compose pull
docker compose up -d --wait
docker compose ps
```

Sign in with the original administrator account. If the installer appears, verify the project name and storage mounts before proceeding. Changing the database type does not migrate data.

<a id="source-build"></a>

<details>
<summary>Build and run modified source</summary>

Run these commands from the repository root. A new installation defaults to SQLite.

```sh
docker build -t cf-saas-panel:local .
PANEL_IMAGE=cf-saas-panel:local docker compose up -d --wait
docker compose logs web
```

If `.env` already exists, also update `PANEL_IMAGE` in that file to use the local build on subsequent starts.

</details>

For a PHP deployment, use PHP 8.3+, `public/` as the Web root, and a separately supervised PHP CLI worker. MySQL requires 8.0+ and `pdo_mysql`. SQLite requires 3.38+ and `pdo_sqlite`. The application runs without Redis or a Node.js runtime. See the [deployment instructions](docs/DEPLOYMENT.md).

<a id="usage"></a>

## Usage

Edit the panel’s own URL under **System settings → Panel URL**. Configure the new domain, web server and HTTPS first. Saving keeps the current page open; sign in again on the new domain. This setting is separate from business-domain SaaS onboarding.


Choose **简体中文 / English** on the installation, sign-in, or console page. The browser remembers your selection; the first visit uses a supported browser language, falling back to Simplified Chinese. Domain names, account names, DNS content, and raw diagnostic data retain their original values.

### Add a domain to Cloudflare

From the **Domains** overview, select **Add zone**, choose saved credentials and a target Cloudflare account, and enter a registered domain. The panel creates a full DNS zone through the Cloudflare API and displays its assigned nameservers and pending status. Existing zones in the same account are reused without changing DNS. If account discovery is unavailable, enter the Cloudflare Account ID manually.

Review website, email and other DNS records in Cloudflare before changing nameservers at your registrar. Use **Zone / nameservers** on the records page to refresh status; panel onboarding becomes available once the zone is active. Credentials must permit creating the target zone; a token restricted to existing zones may not cover a new domain. The panel does not purchase domains or change registrar settings.

### Bind a Cloudflare service

In **Accounts → Cloudflare accounts → SaaS service settings**, select the Cloudflare zone responsible for certificates and validation. The panel reads its fallback origin and standard CNAME candidates. A unique match is filled automatically; choose once when several candidates exist. Historical origin presets remain available in these settings.

Use an API Token with **Zone → Zone → Read**, **Zone → DNS → Edit**, and, for the SaaS account, **Zone → SSL and Certificates → Edit**. Restrict access to the required zones. Account email plus Global API Key is also supported. Credentials are encrypted and excluded from exports, public source, and images. See [deployment instructions](docs/DEPLOYMENT.md) for permissions and origin requirements.

### Create business records

Everyday work uses **Preferred targets** and **Domains**:

1. Select an authorized entry zone such as `aaa.com`, enter a prefix such as `cn`, and provide a preferred CNAME or an IP group. Enter one address per line, up to 10; mixed IPv4 / IPv6 is supported.
2. Save the entry as `cn.aaa.com`, optionally make it the default, then create a business record with its name, origin IP, and selected entry. You can choose a CNAME origin instead.
3. On first use, the worker configures entry DNS, completes SaaS / TXT validation, and applies the business CNAME. Saving configuration initially creates a local plan; the interface distinguishes pending and applied configuration.

```text
Business hostname dns.xxx.com
  CNAME → Custom entry cn.aaa.com
             CNAME → Your selected preferred hostname
             or A / AAAA → Your preferred IP group
  Via Cloudflare → This record's origin IP / CNAME
```

Multiple business records can share an entry; each business record still uses one CNAME. The IP group is published at the entry hostname. There is no automatic speed testing or failover.

<details>
<summary>Shared entries, independent origins, and compatibility</summary>

An entry's zone, prefix, and targets are protected once it is referenced or deployment has started. To change a target, create another entry and switch business records through the normal validation and rollback workflow. Removing a business record or local entry configuration retains shared entry DNS. Review other users before manually deleting it in Cloudflare. Upgrades do not rewrite legacy DNS automatically.

In preferred mode, origin IPs and CNAME origins receive an independent proxied alias in the SaaS zone for that business record. Changing one origin does not modify other records. DNS-only and proxied modes write the origin directly and skip SaaS onboarding.

Choose **Preferred** when creating a record, enter the origin IP or CNAME, and select an entry. Enter an optional origin prefix such as `web01` for `web01.example.com`, click **Generate**, or leave it blank. The suffix comes from the SaaS zone. Bulk changes use separate origin names for each record.

If there is no dedicated standard CNAME, the panel can use the verified active fallback origin for onboarding. Already working SaaS configurations can still be adopted with DNS unchanged. Check actual connectivity through the selected preferred entry.

When switching a DNS-only or proxied CNAME to preferred mode, leave the existing record in place. Preview makes no DNS changes. After confirmation, the worker saves and removes a conflicting CNAME before requesting a new SaaS hostname, then writes the validation route immediately. This may briefly interrupt service. If the request fails, the worker attempts to restore the original record and stops if it detects conflicting external changes.

For example, business DNS may be `aaa.aaa.com CNAME cn.aaa.com`, with the entry pointing to a preferred hostname or IP group and an independent alias pointing to that record's origin. Check the origin's virtual host, certificate, TLS, and SNI requirements in the [deployment instructions](docs/DEPLOYMENT.md).

</details>

<details>
<summary>Import/export, batch deletion, and rollback</summary>

Exports contain configuration and onboarding plans, excluding Cloudflare tokens, passwords, API keys, application keys, and live cloud resource IDs. Before importing on another server, add accounts, synchronize their zones, and bind the file's account references. A single-zone export includes only its dependencies and excludes global defaults. Full disaster recovery requires database and private storage backups.

Before deleting A, AAAA or CNAME records, review the references shown for each row. An undeployed entry targeting `edge.example.com` will appear when you delete the A record for that name. Update the reference first or acknowledge the impact. Protected records remain blocked. Refresh DNS before previewing. The check covers panel configuration and the current zone's cached records.

In a single or batch deletion preview, administrators can select individual unused entries for removal. All options start unchecked and reset on a new preview. The worker archives selected local configurations only after verifying the last address is gone. Failed deletions, replacement records, changed targets, disabled entries, default selections, deployments and active dependencies keep the entries protected.

Default batch deletion removes the currently matching A / AAAA / CNAME onboarding records without restoring old DNS, and cleans up panel-owned SaaS hostnames and validation records. Unrelated TXT / MX, reused cloud hostnames, and historical resources are retained. The confirmation dialog also offers restoring original DNS or removing local management only. “Queued” means accepted for background work; check record details for the cloud result.

Job details retain the latest HTTPS failure, including the cURL code and elapsed time when available. Each check can make one extra attempt after a transient transport failure with no HTTP response. Certificate verification errors and unexpected status codes or keywords do not trigger that extra attempt.

Each domain has its own applied snapshot. After editing an entry or origin preset, submit a configuration switch from record details to apply the new values. Failure recovery and manual rollback affect only that change. If external modifications occur during execution, the panel stops overwriting and records the conflict.

</details>

### Recover from a failed task

Open **View logs** in domain details to browse 30 entries per page. Select one of the latest 30 tasks, click a task ID in a log entry, or choose **Enter a task ID…** for an older task. **Errors only** shows task failures, DNS operation failures and automatic recovery after a failed switch. New entries stay out of the current pages until you select **Refresh** or change the filters.

Open the record details to review the failed step and logs. An initial failure shows one failure and zero automatic retries. Queued retries count only once execution starts. Validation polls have their own counter. After correcting the cause, retry the task. Transient failures allow up to eight automatic retries. Validation waits up to 30 minutes. A manual retry starts a new window, with a 10-second cooldown. The diagnostic copy omits hostnames, IP addresses, secrets and raw error messages.

- **Undo and clean up** restores the original routing and removes only verified resources created by that task. The local record remains available for review and eligible records can be onboarded again.
- **Delete record** performs the same cleanup for failed onboarding or initial adoption before removing the local record. Failed cleanup can be retried. Deleting an already reverted record only removes its local entry.
- Active records keep their existing removal options. After a failed switch restores the previous configuration, the next attempt requires a manual retry.

### Adopt existing SaaS

1. Add and synchronize accounts. The panel discovers enabled Cloudflare accounts automatically; you can restart discovery from **Import existing SaaS**. Business DNS, SaaS, and entry zones may belong to different accounts.
2. Review business hostnames, Cloudflare hostname and certificate status, CNAME chains, and real origins. Unambiguous CNAMEs and known origins are filled automatically. Third-party targets or ambiguous accounts require confirmation. DNS resolution does not establish target performance.
3. Choose **Select all on page** to select eligible hostnames. The panel skips managed and unavailable rows. You can select up to 20 across pages. Changing the search clears the selection.
4. In **Review and import**, check the DNS chains before using **Select all preferred routing confirmations**. Choose ambiguous DNS routes individually. Changing a checkbox requires a new preview.
5. Check the import plan and submit the verified rows separately. Preview writes are rolled back locally. Confirmation rereads cloud resources to detect changes and preserves their external ownership. Retries skip successful rows.
6. Adoption preserves the existing SaaS hostname, preferred route and origin. Checks are normally read-only. For expired certificates and timed-out TXT validation, confirmation queues an automatic retry. The worker skips the retry if a replacement is already active.
7. The worker checks hostname and certificate status, DNS, origin and HTTPS before reporting success. It removes only temporary TXT records it created. For imports stalled on either error in an older version, select **Retry certificate validation** in the domain details.

Discovery is paginated and can pause or resume. Permission errors, failed pages, loops, and unsupported records are reported. Scope follows account permissions; external DNS marks the discovery boundary. Wildcards, proxied business records, and unverifiable origins are currently read-only. Multi-address origins are retained as a complete set rather than choosing an arbitrary IP.

Configuration exports omit adoption baselines and live ownership. To take over existing resources from another installation, use discovery and adoption; use database and application-key backups for full disaster recovery.

### Release an entry after removing a SaaS hostname in Cloudflare

1. Sync DNS for the business and entry zones. A completed discovery scan flags past hostnames it could not find. You can also open **Recheck cloud resources** on the preferred entries page.
2. Select the former domain and click **Check and preview**. Verify the SaaS zone, original hostname ID, business hostname and entry. The preview expires in five minutes.
3. Select **Confirm release** to repeat the read-only checks. A replacement with the same name, remaining DNS records, missing permissions or a timeout keep the entry protected.
4. Remove the local entry separately or choose **Preview unused resources**. Cleanup still requires a matching entry revision and DNS deletion receipt. The panel checks cloud resources again before removal. DNS deletion leaves these entries in place for separate review.

### Clean up recheck receipts from older versions

If you released protection and deleted an entry on beta.51, open **Preview unused resources** on the preferred entries page. Review the domains and IDs under **Recheck receipts for archived entries**. Check the rest of the list as well. Confirmation applies to all eligible items in that preview. Canceling leaves the data unchanged.

Receipts still needed by other entries or aliases stay in place. Removing a receipt preserves Cloudflare records, historical snapshots and previous audit events.

<a id="docs"></a>

### Recovering a moved SaaS hostname

**Switch needs attention** means the switch has stopped. Check the hostname, current DNS records and failure message in domain details. The certificate may still be valid. Once you retry, the domain shows **Switching configuration** until the worker verifies the change. Previous changes and audit events remain available.

If Cloudflare has recovered but the panel still shows `moved`, retry the job from domain details or retry the linked DNS operation once. The worker keeps the current CNAME and checks the live hostname, certificate and DNS records. Once both statuses are `active`, the worker waits at least 120 seconds and checks again before continuing the job. The deadline survives worker restarts.

Open the domain details and choose **Preview hostname recovery**. Check the hostname, original target and temporary SaaS target. Confirming can briefly route traffic through the standard target. Scheduled checks and ordinary retries do not authorize a temporary switch.

If the hostname changes to `pending` or `active` before confirmation, the old approval expires. The panel updates the verified statuses and keeps the current CNAME. While validation is pending, the worker checks at intervals of at least 30 seconds, up to eight times within five minutes, even if you close the page. Use **Recheck Cloudflare status** after a timeout. Once both the hostname and certificate are active, choose **Continue original task** and confirm. The worker verifies stability again after 120 seconds before proceeding.

After the original CNAME is back, allow 120 seconds for a read-only check. Wait for the job to finish even if the hostname and certificate already appear active. If the hostname moves again, check that the preferred target still routes to the correct SaaS zone. If DNS changes after preview, confirmation stops. Filter the audit log by **Errors only** and look for `saas.recovery_blocked`.

Recovery requires a panel-created SaaS hostname and a single DNS-only CNAME with a matching creation receipt. Review adopted resources, reused hostnames, IP groups and incomplete receipts in Cloudflare. If an external edit stops recovery, DNS may still point to the temporary target. Check the live record and job log before continuing.

## Documentation

The detailed documents below are currently maintained in Simplified Chinese.

| Document | Contents |
| --- | --- |
| [Technical design](docs/TECHNICAL_DESIGN.md) | Source layout, service responsibilities, data, and task design |
| [Deployment](docs/DEPLOYMENT.md) | Docker and PHP installation, permissions, upgrades, and backups |
| [Public API](docs/API.md) | Authentication, scopes, endpoint contracts, and examples |
| [Verification status](docs/IMPLEMENTATION_STATUS.md) | Version-specific results, Docker / real Cloudflare checks, and future work |
| [Changelog](CHANGELOG.md) | Versions and changes |
| [Contributing](CONTRIBUTING.md) | Isolated tests, contribution requirements, packaging, and releases |
| [Security reporting](SECURITY.md) | Private reports and sensitive information handling |

## Testing and development

Run `node tests/browser-init.js` for full dashboard initialization checks and `node tests/i18n.js` for browser translation checks. See [Contributing](CONTRIBUTING.md) for PHP / MySQL and isolated HTTP tests. On a Linux host with Docker Engine, Compose, and curl, run `sh tests/docker-smoke.sh` to build the source and test installation, APIs, worker health, restart, and container replacement persistence. To test the released image instead, set `PANEL_SMOKE_IMAGE=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69`.

Run `PANEL_SMOKE_DB=sqlite sh tests/docker-smoke.sh` to verify SQLite installation and persistence. Version-specific results are recorded in the [verification status](docs/IMPLEMENTATION_STATUS.md). CI results for published commits are available in [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml).

<a id="license"></a>

## License and attribution

This is an independent project and is not affiliated with or endorsed by Cloudflare. The repository does not include usable credentials, a public preferred entry service, or production configuration. Keep real credentials out of source, issues, and screenshots.

Copyright © 2026 [Sigusama](https://github.com/Sigusama) and contributors.

The source, documentation, and original visual assets use **GNU Affero General Public License v3.0 only (SPDX: AGPL-3.0-only)**. See [LICENSE](LICENSE) for the full terms and [NOTICE](NOTICE) for attribution. Preserve copyright and license notices and follow the corresponding-source and same-license requirements. Modified versions offered over a network must provide remote users with access to the corresponding source as required by the license.

Provide the complete corresponding source and build / installation instructions for the running version, with an easily discoverable source link. External runtimes, container images, and trademarks follow their respective terms. This software is provided without warranty; LICENSE governs the specific rights and obligations.
