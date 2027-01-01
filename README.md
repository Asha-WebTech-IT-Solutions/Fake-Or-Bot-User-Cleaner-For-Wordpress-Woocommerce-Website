<p align="center"><img src=".github/assets/banner.png" alt="Asha Bot User Cleaner, a free WordPress plugin" width="100%"></p>

![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue) ![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759b) ![WooCommerce](https://img.shields.io/badge/WooCommerce-supported-7f54b3) ![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4) ![Version](https://img.shields.io/badge/version-1.0.0-2ea44f)

**Thousands of fake users on your site?** This plugin finds them, shows them and deletes them in bulk. Staff and real customers are always kept.

[Install](#install) · [How to use](#how-to-use) · [Who is kept](#who-is-always-kept) · [For developers](#for-developers) · [FAQ](#faq)

## Why use it

- **Made for big lists.** It works in small parts, so the server does not stop in the middle.
- **Keeps real people.** It reads WooCommerce orders, also guest orders with the same email.
- **Checks twice.** Every user is checked again just before deleting.
- **Stops on errors.** If the database has a problem, nothing more is deleted.
- **Look before you delete.** See the list on screen or download it as CSV.

![The plugin screen](.github/assets/screen.png)

## Install

1. On this page, click **Code > Download ZIP**.
2. In WordPress, open **Plugins > Add New > Upload Plugin** and choose the ZIP.
3. Click **Activate**.

You need WordPress 6.0 or newer and PHP 7.4 or newer. WooCommerce is not required.

## How to use

> [!WARNING]
> Deleted users cannot come back. Take a full database backup first.

1. Open **Tools > Bot User Cleaner**.
2. Click **Turn off signup** if you do not need open signup.
3. Click **Scan users**. This does not delete anything.
4. Download the list and read it.
5. Choose the group, tick **I took a backup**, type `DELETE` and click the button.
6. Keep the page open until it says **Finished**.

## The two groups

| Group | Meaning | Safe to delete? |
| --- | --- | --- |
| **Sure bots** | The name has an advert, like USD, promo code or a web link, and there is no order | Almost always |
| **Never ordered** | No order, address, phone, post or approved comment | Check first. A few can be real people who only signed up |

## Who is always kept

- You, user number 1, and every user with a role other than customer or subscriber
- Customers with an order, in any order status
- Users whose email was used in a guest order
- Users with a billing or shipping address, or a phone number
- Users with a post or an approved comment

> [!IMPORTANT]
> The plugin does not read course, forum or membership plugins. Those members can be in **Never ordered**. Check the list, or protect them with the filter below.

## For developers

Keep more users with one filter:

```php
add_filter( 'asha_bot_user_cleaner_keep', function ( $keep, $user_id ) {
	return $keep || get_user_meta( $user_id, 'my_course_member', true );
}, 10, 2 );
```

## FAQ

**Can I delete only old accounts?** Yes. Choose a date in "Only accounts that joined before".

**Can I stop it in the middle?** Yes, click **Stop**. Users that were already deleted stay deleted.

**Does it work on multisite?** No. It is turned off there for safety.

**How do I check for a hack too?** See our other free plugin, Asha Malware Scanner.

## Help and ideas

Found a problem or have an idea? Open an issue. To change the code, read [CONTRIBUTING.md](CONTRIBUTING.md). For security problems, read [SECURITY.md](SECURITY.md).

## Licence

[GPL-2.0-or-later](LICENSE). You can use, change and share this project for free, also for client work. Keep the licence and the copyright line.

Copyright (C) 2027 Asha WebTech IT Solution Private Limited.

## Designed and developed by

<table><tr><td>

**Asha WebTech IT Solution Private Limited**<br>
Chandrabhan Singh Dhakad, Full Stack Developer<br>
Bhopal, India

[Company website](https://ashawebtechitsolutions.com/) · [Personal website](https://chandrabhansingh.in/) · [info@chandrabhansingh.in](mailto:info@chandrabhansingh.in)

</td></tr></table>

Do you need a WordPress website, a custom plugin or an online shop? Write to us.
