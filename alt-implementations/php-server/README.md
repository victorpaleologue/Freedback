# Freedback server for PHP hosting

This is a Freedback server for ordinary web hosting: PHP, MySQL and nothing
else to keep running. It receives ratings, comments and tags about web pages,
and serves them back to anyone who asks.

It is **experimental**. It passes the same end-to-end test as the main server,
written in Rust, but its [certification](https://github.com/victorpaleologue/freedback/blob/main/alt-implementations/php-server/DEVELOPMENT.md)
is not complete. If you can run a permanent process or Docker, use the
[main server](https://github.com/victorpaleologue/freedback/blob/main/docs/hosting.md)
instead.

Installing takes seven steps, in this order. Each ends with something to check.
If a check fails, look at [Troubleshooting](#troubleshooting) before going on.

## Before you start

Your hosting must offer:

- **PHP 8.1 or newer**, with the `pdo_mysql` and `openssl` extensions.
- **MySQL 5.7 or newer, or MariaDB 10.3 or newer**, with one empty database.
- **Apache or LiteSpeed**, with `.htaccess` files allowed. Nginx alone does not
  read them.
- **HTTPS** for the address you will use.

Have these at hand:

| What | Example |
|---|---|
| The address of the server | `https://feedback.example.com` |
| Database host, name, user and password | `localhost`, `freedback`, `freedback`, … |
| A way to upload files | SFTP, FTP over TLS (FTPS) or the file manager of your hosting panel |

## 1. Get the package

You need `freedback-php-server-0.4.0.zip`. To build it from this repository,
run this on a computer with PHP, Composer and `zip`:

```sh
alt-implementations/php-server/bin/build-package.sh
```

The last line it prints is the path of the zip file. Unzip it on your computer.
You get one folder, `freedback`.

**Check:** the folder contains `freedback/ontology/shapes.ttl`. These are the
rules that everything published must follow.

## 2. Prepare the address

In your hosting panel, create a subdomain such as `feedback.example.com`. Set
its web root (also called *document root*) to `freedback/public`, inside your
hosting space. If the panel wants an existing folder, create an empty one.

If the panel only lets you choose a top-level folder, choose `freedback`. That
works too: the package blocks access to the private files in it.

If your upload account opens directly in the web root, with no folder to choose,
that is the same case. In step 5, upload the *contents* of `freedback` there.

Then turn on HTTPS for the subdomain.

**Check:** `https://feedback.example.com` opens without a certificate warning.
An error page or an empty listing is fine at this point.

> Choose this address with care. It becomes part of the public id of everything
> published on the server, so changing it later breaks existing links.

## 3. Prepare the database

In your hosting panel, create a database and a user for it. The server itself
only needs the rights `SELECT`, `INSERT`, `UPDATE` and `DELETE`. If your host lets
you create two users, import with the one that has all rights, and give the
limited one to the server in step 4. Otherwise one user with all rights is fine.

Then import the file `freedback/schema/schema.sql` into that database:

- **With phpMyAdmin:** click the database on the left, open the *Import* tab,
  choose the file, and confirm.
- **With a command line:** `mysql -h HOST -u USER -p DATABASE < schema/schema.sql`

**Check:** the database now has two tables, `annotations` and `tombstones`.

## 4. Write the configuration

On your computer, in the `freedback` folder, copy `config.example.php` to
`config.php`. Open the copy in a text editor and fill in:

- `base_url`: the address from step 2, starting with `https://` and without a
  slash at the end;
- `db_host`, `db_name`, `db_user` and `db_password`: the values from step 3. Put
  a backslash before any `'` or `\` in the password;
- `check_key`: a long random word, such as 30 letters and digits. It protects
  the check page in step 6.

Leave the rest as it is. [Configuration](#configuration) explains every setting.

**Check:** `config.php` is next to `config.example.php`, not inside `public`.

## 5. Upload

Upload everything inside your local `freedback` folder to the `freedback` folder
of your hosting space. Two things often go wrong here:

- **Hidden files.** There are two files named `.htaccess`, one in `freedback` and
  one in `freedback/public`. Your computer or FTP program may hide them. In
  FileZilla, use *Server › Force showing hidden files*.
- **Interrupted uploads.** There are about 60 files. If your program reports failed
  transfers, send those again.

**Check:** `https://feedback.example.com/` shows a line of text starting with
`{"name":"freedback-php-server"`.

## 6. Run the installation check

Open this address, with your own `check_key` at the end:

```
https://feedback.example.com/check.php?key=YOUR_CHECK_KEY
```

With SSH access you can run `php public/check.php` in the `freedback` folder
instead. Make sure that it uses the same PHP version as the website.

**Check:** every line starts with `OK`, and the last lines say `Everything is in
order.` A line starting with `FAIL` is followed by what to do about it. Fix it
and reload the page.

Then set `check_key` back to `''` in `config.php` and upload that file again.
The check page switches itself off.

## 7. Run the smoke test

This test acts like real users: it publishes, reads, edits and erases a few
annotations through the public address. Run it on any computer that has PHP with
the `curl` extension, from the unzipped `freedback` folder:

```sh
php bin/smoke-test.php https://feedback.example.com
```

It uses an invented page and a throwaway key, and erases what it published. Only
the ids of the erased items remain.

**Check:** the last line is `All good.` Your server is ready.

## Use it on a web page

Add this to any page that should collect feedback:

```html
<script src="https://freedback.net/widgets/freedback-widgets.js"></script>

<freedback-stars
  data-target="https://example.com/my-article"
  data-read="https://feedback.example.com/annotations/"
  data-publish="https://feedback.example.com/annotations/"
  data-sign></freedback-stars>
```

`data-target` is the address of the page being rated. `data-sign` gives each
visitor their own key, kept in their browser. The
[widgets guide](https://github.com/victorpaleologue/freedback/blob/main/widgets/README.md)
covers comments, thumbs, tags and more.

## Configuration

All settings are in `config.php`. A change applies to the next request.

| Setting | Meaning | If left out |
|---|---|---|
| `base_url` | Public address of the server | Required |
| `db_host`, `db_name`, `db_user` | Database access | Required |
| `db_password` | Database password | Empty |
| `db_port` | Database port | `3306` |
| `cors_allow_all` | Lets pages on other domains use this server | `false` (the example file says `true`) |
| `cache_max_age` | Seconds during which browsers may reuse a list of results | `30` |
| `default_license` | Web address of the license for annotations that state none | None |
| `app_keys` | Keys that allow publishing (see below) | Anyone may publish |
| `read_keys` | Keys that allow reading (see below) | Anyone may read |
| `oauth_tokens` | Apps that publish for their users (see below) | None |
| `check_key` | Enables the check page | Page is off |

**Who can publish?** Anyone, unless you set `app_keys`. Each author signs with their own key, and only that
key can erase the result. This server does not limit how much one person
publishes, so use your host's protections if you need a limit.

**A private server.** To collect feedback from your own app and keep it to
yourself, set both lists of keys, with a different long random key in each:

```php
'app_keys' => ['my-app' => 'a-long-random-key'],
'read_keys' => ['me' => 'another-long-random-key'],
```

A client sends its key with each request, in the header `Freedback-Key`.

- The **app key** only allows publishing. You can put it in your app, but it is not
  a secret there: anyone can unpack an app and read it. It keeps strangers and
  robots away, and no more. With it, nobody can read, change or erase feedback.
- The **read key** gives access to everything. Never put it in an app.
- Each installed app still signs with its own key, made on the device. Authors can
  erase their feedback without an app key, even after you change it.

If an app key is abused, remove it. Versions of the app that use it can no longer
publish. So give each app, or each major version, its own key.

To run the smoke test on a private server, give it both keys:

```sh
FREEDBACK_APP_KEY=… FREEDBACK_READ_KEY=… php bin/smoke-test.php https://feedback.example.com
```

**App tokens.** An app can publish without a signature by sending a secret token.
Each token stands for one user of one app:

```php
'oauth_tokens' => [
    'a-long-random-token' => ['my-app', 'user-42'],
],
```

Keep tokens on the app's own server. Never put one in a web page or in an app that
you distribute: whoever finds it can act as that user.

## Day to day

**Update.** Back up the database and `config.php`. Upload the new package over the
old one; it contains no `config.php`, so yours stays. Then repeat steps 6 and 7.
Coming from version 0.1.0, delete `bin/freedback-sidecar`, and the `sidecar`
setting if you have one: they are no longer used.

**Back up.** Save the database and `config.php`. Authors have the right to erase
what they wrote, and old backups still contain it, so do not keep backups longer
than you need.

**Read errors.** Visitors only ever see `internal server error`. The reason is in
the PHP error log of your hosting panel, on lines starting with `freedback:`.

**Remove.** Delete the subdomain, the `freedback` folder and the database.

## Troubleshooting

| What you see | What to do |
|---|---|
| The host's own *Internal Server Error* page | `public/.htaccess` is missing (step 5), or the host refuses something in it. The web server's error log says which. |
| `{"error":"internal server error"}` | `config.php` or the database. Run the check (step 6). |
| *Forbidden*, with `unable to read htaccess file` | The web server may not enter the web root. Set the permissions of that folder to `711`, or `755` if that is not enough. |
| A list of files, or *Forbidden* | The web root is wrong (step 2), or the `.htaccess` in `freedback` is missing (step 5). |
| The address itself works, but `/annotations/` says *Not Found* | The host ignores `.htaccess`. Ask them to allow it (`AllowOverride All`). |
| A page of PHP code | PHP is off for this subdomain. Turn it on in the panel. |
| `Nothing to see here` on the check page | The key in the address differs from `check_key`, or `config.php` was not uploaded. |
| Check: `FAIL  validator` | Files are missing or damaged. Upload the whole package again. |
| Check: `FAIL  base_url matches…` | Correct `base_url`. It must be exactly the address you use, including `www.` if any. |
| Smoke test stops at `/.well-known/freedback` | Some hosts reserve `/.well-known` for certificates. Ask them to let other names through. |
| Smoke test fails on *sees the Authorization header* | The host removes it. Only app tokens are affected. |
| `publishing here needs an app key`, or `reading here needs a read key` | This server is private. Send the key in the header `Freedback-Key`. |
| Widgets show nothing, and the browser console mentions *CORS* | Set `cors_allow_all` to `true`. |

Still stuck? [Open an issue](https://github.com/victorpaleologue/freedback/issues)
with the output of the check page. It shows your server's address but no password.
