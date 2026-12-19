# Third-party code in BuddyBot

BuddyBot is GPL-2.0-or-later. It bundles the libraries below. Each one is licensed under terms that are
compatible with the GPL. The combined work is distributed under the GPL.

## PHP

| Library | Version | Licence | Where | Upstream |
| --- | --- | --- | --- | --- |
| Freemius WordPress SDK | 2.13.5 | GPL-3.0-or-later (see `app/Advisor/Licensing/freemius/LICENSE.txt`) | `app/Advisor/Licensing/freemius/` | https://github.com/Freemius/wordpress-sdk |

The Freemius SDK handles licensing and optional usage data. It stays quiet until the site owner opts in.
The data it can send is described in the "External services" section of `readme.txt`.

## JavaScript

The admin app in `app/Advisor/assets/build/` is compiled from `app/Advisor/assets/src/`. It doesn't bundle
third-party runtime code besides webpack helpers (MIT). WordPress packages and React load from WordPress core.
See `app/Advisor/assets/THIRD-PARTY.md`.

## Data

`app/Advisor/Providers/data/model-catalogue.json` is BuddyBot's own data.
