# NovaPanel VPS server manager for FOSSBilling

Sells [NovaPanel VPS](https://novapanel.dev/vps) servers through
[FOSSBilling](https://fossbilling.org)'s hosting products.

Full guide: [novapanel.dev/docs/vps/fossbilling](https://novapanel.dev/docs/vps/fossbilling).

## What it does

| FOSSBilling action | NovaPanel VPS |
|---|---|
| Create order | The customer's panel account (on their first order) and the server, on the panel plan named like the hosting plan |
| Suspend | The server is suspended and powered off |
| Unsuspend | The suspension is lifted and the server started again |
| Cancel order | The server and its disks are deleted; the customer account stays |
| Change plan | The server moves to the panel plan named like the new hosting plan |
| Change password | The customer's panel password; every signed-in session ends |
| Change domain | The server's hostname |
| Change username | The server's billing reference moves with it |
| Log in to control panel | A single-use link: the customer arrives signed in, on that server's page |
| Synchronize | Reports the server's real suspension state back to billing |

Creating is safe to retry: a server already made for the order is found by its
billing reference and nothing new is made.

## How FOSSBilling's hosting fields map

FOSSBilling's server modules are built for web hosting. This module maps them
like this:

- **Hosting plan → panel plan, by name.** A hosting plan called `Small` in
  FOSSBilling provisions the panel's plan called `Small` (case doesn't matter).
  The panel plan sets the CPU, memory, disk, bandwidth and speed.
- **Order's domain → the server's hostname.**
- **Order's username → the server's billing reference** (`fossbilling:<username>`),
  kept on the server where only staff see it, so the order finds its server
  even after the customer renames it in the panel.
- **Customer's email → the customer account** in the panel. The first order
  makes it, with the order's password as their panel password; later orders
  reuse it.

Optional settings per hosting plan, under the plan's custom values in FOSSBilling:

| Name | Value | Default |
|---|---|---|
| `image` | An OS image's name in the panel, e.g. `Debian 12` | The panel's first enabled image |
| `location` | A location's name in the panel | Any location with room |
| `network` | `nat` or `public` | The panel's default |

## Requirements

- NovaPanel VPS **0.2.8 or newer**.
- An admin API token from the panel: **Integrations → API tokens**.
- FOSSBilling able to reach the panel over HTTPS (port 443, or 8443 before
  the panel has a certificate).

## Downloads

Two archives on each [release](https://github.com/teriyakiuk/novapanel-vps-fossbilling/releases):

- `novapanel-vps-fossbilling-x.y.z.zip`: everything, for installing by hand. Start here.
- `novapanel-vps-module-x.y.z.zip`: the service-page module only, laid out so
  FOSSBilling can install it from the extension directory. Not useful on its
  own: it needs the server manager (`NovapanelVps.php`), which FOSSBilling
  cannot install automatically.

## Install

1. Copy `NovapanelVps.php` to `src/library/Server/Manager/NovapanelVps.php` in
   your FOSSBilling installation (in a release download, `library/Server/Manager/`).
2. In FOSSBilling, go to **System → Hosting Plans and Servers → New server**
   and pick **NovaPanel VPS**.
3. Fill in:
   - **Hostname**: the panel's address, e.g. `panel.example.com`
   - **Port**: `443`
   - **Secure connection**: on
   - **API token**: the token you created above
4. Press **Test connection**.
5. Make a hosting plan for each panel plan you sell, named exactly like it,
   then a hosting product that uses the server and the plan.

Lint the file first if you have shell access:

```
php -l src/library/Server/Manager/NovapanelVps.php
```

## The customer's service page (recommended)

`modules/Novapanelvps` replaces FOSSBilling's hosting box on a VPS order's page
with a page made for a server:

- status, with **Start / Restart / Stop / Force stop** buttons (Force stop turns
  the server off at once, for one that doesn't answer Stop; it needs NovaPanel
  VPS 0.2.14 or newer)
- **Open control panel**, signing the customer straight in on that server
- CPU, memory, disk and this month's **traffic** against the allowance
- **graphs** of CPU, memory and network over 24 hours, 7 or 30 days
- how to connect: addresses, NAT port forwards, `root` and the root password
  (fetched only when the customer clicks to show it), a ready `ssh` command
- changing the **control panel** password, said plainly not to be the root
  password

Copy the folder to `modules/Novapanelvps` in FOSSBilling and activate
**NovaPanel VPS** under **Extensions → Overview**. Nothing in FOSSBilling is
edited: the page plugs into FOSSBilling's widget slot on the order page, and
hosting orders on other servers keep FOSSBilling's own box. It follows the
theme's light and dark modes and works at phone width.

## Worth knowing

- **The admin's "log in" button opens the sign-in page.** FOSSBilling only asks
  for a single-use link from the **client area**. Test it as the customer.
- **The Import checkbox on the admin's New order form** means "the server
  already exists, just record it". FOSSBilling then never calls the module.
- **A customer with an existing panel account** keeps their own panel
  password; a later order's password doesn't replace it.
- **Downgrades that shrink the disk are refused.** A server's disk can grow
  but not shrink, so a move to a plan with a smaller disk fails with that
  reason.

## Licence

Apache-2.0.
