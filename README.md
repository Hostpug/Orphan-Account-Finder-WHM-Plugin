# GenHost Orphan Finder

A WHM plugin for root. It lists the cPanel accounts that no longer use this server, and how much disk space they take.

It is read-only. It never suspends, changes or deletes an account; you do that in WHMCS or WHM after checking.

## Install

Needs cPanel & WHM with cPanel's own PHP 7.4 or newer, and outgoing UDP port 53 to the DNS resolvers (1.1.1.1 and 8.8.8.8 by default).

```bash
cd /root
git clone https://github.com/Hostpug/Orphan-Account-Finder-WHM-Plugin.git
cd Orphan-Account-Finder-WHM-Plugin
bash install.sh
/usr/local/cpanel/3rdparty/bin/php /usr/local/genhost-orphan/bin/scan.php   # first scan
```

Then open WHM as root > Plugins > GenHost Orphan Finder. A scan also runs every night between 4 and 5. To upgrade, run `git pull && bash install.sh` in the same folder. `uninstall.sh` removes the plugin; `--purge` also removes its data.

## How an account is judged

The scan looks up every domain of every account (main, addon, alias, subdomain) in public DNS. The first line that fits decides:

| Finding | Tab |
|---|---|
| A domain, or its www, points to this server (IPv4 or IPv6) | In use |
| Its MX, or its `mail.` name, points to this server | In use |
| It uses our nameservers, or the customer's own nameservers with an address of this server. Deleting the account would delete its DNS zone | In use |
| Behind a CDN such as Cloudflare, and the account had traffic | In use |
| A DNS lookup failed, or its nameservers have no address in DNS | Needs review |
| Behind a CDN, with almost no traffic | Needs review |
| Reseller that owns other accounts | Needs review |
| Account younger than 30 days | Needs review |
| DNS points elsewhere, but the account had 10 MB of traffic or more this month and last | Needs review |
| Someone logged in to cPanel in the last 90 days | Needs review |
| None of the above | **Orphan** |

The lists are paged (25 to 200 rows). Search, status filter and sorting cover every account, not only the page you see, and the CSV contains every match.

The **Resellers** tab groups the accounts by owner: how many each reseller has, how many are orphans or confirmed, and the disk space they use. Open a reseller to see only its accounts. Both lists can be exported.

An orphan shows as *Watching* until it has looked like one for 7 days, then as *Confirmed*. The numbers can be changed under Settings.

The last login date comes from `~/.lastlogin`, which cPanel updates only when someone logs in from a new IP. A recent date shows the account is still used, but an old one does not prove that it is not.

## Before you delete an account

1. Check in WHMCS that the service is not active and paid. The plugin does not know about billing.
2. Ask the customer. Some people use an account only for files or databases.
3. Take a backup and keep it off the server.
4. Terminate it through WHMCS if it has a service there, so that billing stops too.

Use **Keep** for accounts that should stay. They move to the Kept tab.

## Limits

- It cannot see behind a CDN, and knows only the common ones.
- If traffic reaches this server through an address WHM does not list (load balancer, DDoS protection), add it under Settings, Extra server IPs. Otherwise live accounts look like orphans. The plugin warns when more than 60% of accounts do.
- If the nameservers are a DNS cluster that is not in WHM Basic Setup, add their names under Settings.

## Files

| Path | What |
|---|---|
| `/usr/local/genhost-orphan/` | The code, outside the web folder |
| `/usr/local/cpanel/whostmgr/docroot/cgi/genhost-orphan/` | The WHM pages |
| `/var/cpanel/genhost-orphan/` | Settings, Kept list, results, `error.log` |
| `/etc/cron.d/genhost-orphan` | The nightly scan |

## Security

- Only root can open it (`acls=all` in AppConfig, and the code checks again).
- `whmapi1` runs without a shell, and only for `listaccts`, `listips` and `showbw`.
- Forms carry a token tied to the WHM session. All output is escaped.
- The names of the domains on this server are sent to the DNS resolvers you choose. Nothing else leaves the server.

## Development

`php tests/run.php` runs full scans against a fake `whmapi1` and a local DNS server. Keep the code compatible with PHP 7.4 and the line endings LF.
