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
- **Linux on x86_64**, where PHP may start a program (the function `proc_open`).
  Some of the cheapest hosting forbids this. Nothing can replace it, so ask your
  host first: *"Is `proc_open` enabled, and can PHP run a program I upload?"*
- **HTTPS** for the address you will use.

Have these at hand:

| What | Example |
|---|---|
| The address of the server | `https://feedback.example.com` |
| Database host, name, user and password | `localhost`, `freedback`, `freedback`, … |
| A way to upload files | SFTP, FTP or the file manager of your hosting panel |

## 1. Get the package

You need `freedback-php-server-0.1.0.zip`. To build it from this repository,
run this on a computer with Rust, PHP, Composer and `zip`:

```sh
alt-implementations/php-server/bin/build-package.sh
```

The last line it prints is the path of the zip file. Unzip it on your computer.
You get one folder, `freedback`.

**Check:** the folder contains `freedback/bin/freedback-sidecar`. This small
program validates what people publish.

## 2. Prepare the address

In your hosting panel, create a subdomain such as `feedback.example.com`. Set
its web root (also called *document root*) to `freedback/public`, inside your
hosting space. If the panel wants an existing folder, create an empty one.

If the panel only lets you choose a top-level folder, choose `freedback`. That
works too: the package blocks access to the private files in it.

Then turn on HTTPS for the subdomain.

**Check:** `https://feedback.example.com` opens without a certificate warning.
An error page or an empty listing is fine at this point.

> Choose this address with care. It becomes part of the public id of everything
> published on the server, so changing it later breaks existing links.

## 3. Prepare the database

In your hosting panel, create a database and a user with all rights on it. Then
import the file `freedback/schema/schema.sql` into that database:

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
of your hosting space. Three things often go wrong here:

- **Hidden files.** There are two files named `.htaccess`, one in `freedback` and
  one in `freedback/public`. Your computer or FTP program may hide them. In
  FileZilla, use *Server › Force showing hidden files*.
- **Binary mode.** `bin/freedback-sidecar` is damaged if it is sent as text. In
  FileZilla, choose *Transfer › Transfer type › Binary* before uploading.
- **Permission to run.** After the upload, set the permissions of
  `bin/freedback-sidecar` to `755`. In most programs: right-click, *File
  permissions*. On a command line: `chmod 755 bin/freedback-sidecar`.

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
| `oauth_tokens` | Apps that publish for their users (see below) | None |
| `check_key` | Enables the check page | Page is off |
| `sidecar` | Full path of the validator, if you move it | `bin/freedback-sidecar` |

**Who can publish?** Anyone. Each author signs with their own key, and only that
key can erase the result. This server does not limit how much one person
publishes, so use your host's protections if you need a limit.

**App tokens.** An app can publish without a signature by sending a secret token.
Each token stands for one user of one app:

```php
'oauth_tokens' => [
    'a-long-random-token' => ['my-app', 'user-42'],
],
```

Keep tokens on the app's own server. Never put one in a web page.

## Day to day

**Update.** Back up the database and `config.php`. Upload the new package over the
old one; it contains no `config.php`, so yours stays. Set the permissions of
`bin/freedback-sidecar` to `755` again, then repeat steps 6 and 7.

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
| A list of files, or *Forbidden* | The web root is wrong (step 2), or the `.htaccess` in `freedback` is missing (step 5). |
| The address itself works, but `/annotations/` says *Not Found* | The host ignores `.htaccess`. Ask them to allow it (`AllowOverride All`). |
| A page of PHP code | PHP is off for this subdomain. Turn it on in the panel. |
| `Nothing to see here` on the check page | The key in the address differs from `check_key`, or `config.php` was not uploaded. |
| Check: `proc_open is disabled` | Your host forbids it. Ask them to allow it, or choose another host. |
| Check: `validator is not executable` | Set its permissions to `755` (step 5). |
| Check: `could not start the validator` | It was uploaded as text, or the machine is not Linux x86_64. Upload it again in binary mode. |
| Check: `FAIL  base_url matches…` | Correct `base_url`. It must be exactly the address you use, including `www.` if any. |
| Smoke test stops at `/.well-known/freedback` | Some hosts reserve `/.well-known` for certificates. Ask them to let other names through. |
| Smoke test fails on *sees the Authorization header* | The host removes it. Only app tokens are affected. |
| Widgets show nothing, and the browser console mentions *CORS* | Set `cors_allow_all` to `true`. |

Still stuck? [Open an issue](https://github.com/victorpaleologue/freedback/issues)
with the output of the check page. It shows your server's address but no password.
