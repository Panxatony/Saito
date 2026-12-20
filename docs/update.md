# Updating an installation

This is the routine for moving an existing installation to a newer release.
For the specific jump from 5.7 to 8, read [upgrade.md](upgrade.md) first — it
covers the one prerequisite that cannot be fixed halfway through.

## Before you start

> [!IMPORTANT]
> **Saito 8.5.x needs PHP 8.5.** Change PHP first, then Saito — not both in
> one step:
>
> 1. Install PHP 8.5 with the same extensions (`php -m` before and after
>    should list the same modules, plus `lexbor` and `uri`; OPcache is built
>    into 8.5 and has no package of its own). Carry over your `php.ini` and
>    FPM pool settings.
> 2. Point the web server at PHP 8.5 while the installation still runs 8.4.x.
>    8.4.24 and later run on PHP 8.5, so anything that breaks now is the
>    runtime, and going back is a matter of the old pool.
> 3. Only then update to 8.5.x as described below.
>
> A release for PHP 8.5 refuses to run on 8.4: every request ends in a fatal
> error from `vendor/composer/platform_check.php`. **If you cannot move to
> PHP 8.5 yet, stay on 8.4.x** — that line receives security fixes until
> 30 June 2027.

> [!WARNING]
> **Quote `.env` values that contain a space before upgrading to 8.4.10 or
> later.** The reader introduced in 8.4.10 refuses `NAME=two words` where the
> previous one accepted it, and it refuses it during bootstrap — the forum
> answers HTTP 500 and nothing else until the file is fixed.
>
> ```bash
> grep -nE '=[^"'"'"']*[[:space:]]' config/.env
> ```
>
> Anything that matches needs quotes: `export NAME="two words"`. This bit a
> production install on 2026-08-17; the value was `EMAIL_FROM_NAME=macnemo
> Forum`, written years earlier and read without complaint ever since.

Take a backup you have actually restored somewhere once. A dump that has never
been read back is not a backup.

```bash
mysqldump -u <user> -p <database> | gzip > saito-before-update.sql.gz
tar czf saito-before-update.tar.gz /path/to/forum
```

## 1. Get the release

The release tarball ships with `vendor/` installed and the frontend assets
built, so nothing has to be compiled on the server.

```bash
V=<version>
curl -LO "https://github.com/Panxatony/Saito/releases/download/$V/saito-$V.tar.gz"
curl -LO "https://github.com/Panxatony/Saito/releases/download/$V/saito-$V.tar.gz.sha256"
sha256sum -c "saito-$V.tar.gz.sha256"
tar xzf "saito-$V.tar.gz"
```

> Releases up to and including 8.0.9 recorded the checksum with the CI build
> path in it, so `sha256sum -c` cannot find the file. For those, compare the
> hash itself:
> `echo "$(awk '{print $1}' "saito-$V.tar.gz.sha256")  saito-$V.tar.gz" | sha256sum -c -`

The checksum shows that the download is whole. It does not show where the
tarball is from: it lies beside it on the same page. From 8.5.7 and 8.4.32 on
the release pipeline also attests the tarball — a signed statement, kept by
GitHub apart from the release, that this file was built by this repository's
release workflow from the tag. With the GitHub CLI (2.49 or later):

```bash
gh attestation verify "saito-$V.tar.gz" --repo Panxatony/Saito \
    --signer-workflow Panxatony/Saito/.github/workflows/release.yml \
    --source-ref "refs/tags/$V"
```

Earlier releases have no attestation.

## 2. Copy the code, keep your data

Copy everything **except** the paths that hold your own content and settings:

| Keep yours | Why |
|---|---|
| `config/` | database credentials, salts, your forum's configuration |
| `webroot/useruploads/` | members' uploaded images |
| `logs/`, `tmp/` | runtime state |

```bash
rsync -a --delete \
  --exclude 'config/' \
  --exclude 'logs/' \
  --exclude 'tmp/' \
  --exclude 'webroot/useruploads/' \
  "saito-$V/" /path/to/forum/
```

> **The `config/` directory is the expensive mistake.** The tarball contains a
> placeholder `app.php`. Copying the directory wholesale overwrites your
> database credentials *and* your salts — and replacing the salts logs every
> member out and invalidates every outstanding password-reset link. Exclude the
> directory and merge new keys by hand, see the next step.

Note that `config/routes.php` is **application code**, not configuration,
despite living in `config/`. If you deploy by excluding the whole directory,
copy that one file across explicitly — an installation running an old
`routes.php` against new controllers fails in ways that look unrelated to the
update.

## 3. Merge new configuration keys

Releases add options rather than requiring them, so an untouched configuration
keeps working. Still, this is the moment where you would notice something new.

```bash
diff -u /path/to/forum/config/saito_config.php "saito-$V/config/saito_config.php"
diff -u /path/to/forum/config/app.php          "saito-$V/config/app.php"
```

Read the diff and copy individual keys. Do not replace the files.

### `config/.env` and the environment together

Both may be set at the same time. The environment wins: if it defines
`APP_NAME`, the file is skipped entirely, and otherwise the file supplies only
the keys the environment has not already defined.

Earlier versions raised **"Key already defined"** for a key present in both and
answered with an HTTP 500. If you removed a key from one side to work around
that, you no longer have to — putting it back is harmless, and the environment
is the one that counts.

One narrower change to know about if a value contains a backslash before a
dollar sign: `\$` in `config/.env` now resolves to a literal `$`, where it used
to be kept as the two characters `\$`. A password written that way changes
meaning. Bare `$name` and `${name}` behave exactly as before.

## 4. Clear the caches

Route and configuration caches survive a file copy and then describe an
application that no longer exists. The errors that produces read like code
bugs, which is why this step is worth doing even when it seems unnecessary.

```bash
rm -rf /path/to/forum/tmp/cache/models/* /path/to/forum/tmp/cache/persistent/*
```

## 5. Let the updater run

Open the forum in a browser. Saito compares the version recorded in the
database with the version of the code; if they differ it routes you to the
updater instead of the front page. Confirm, and it applies any pending
migrations and records the new version.

> **Check what is pending first if you are crossing 8.3.0 or 8.4.6.** Each of
> those carries a migration that rewrites `entries` in full, and PHP's execution
> limit will cut a rewrite short through the browser: the server finishes it
> anyway, but it may then not be recorded as applied. Run those from the command
> line instead, and read the database section of [upgrade.md](upgrade.md) for
> what to expect.
>
> - **8.3.0** moves the core tables to InnoDB. On an installation whose
>   `entries` is still MyISAM that is five and a half minutes for 680,000
>   postings, with the table locked throughout.
> - **8.4.6** moves nine columns off `timestamp`, which stops working in 2038.
>   Measured between 70 seconds and four and a half minutes for the same number
>   of postings, depending on the server — and on MariaDB 11.2 or later the
>   forum stays writable while it runs.
>
> ```bash
> cd /path/to/forum
> php bin/cake.php migrations status   # what is pending
> php bin/cake.php migrations migrate
> php bin/cake.php schema_cache clear  # not optional -- see below
> ```
>
> From 8.5.2 on, `migrations status` adds the line *"You are using legacy
> phinxlog tables. Run `migrations upgrade` …"*. Leave it be: Saito keeps its
> migration history in `phinxlog` on purpose and will move every installation
> to the new table together, in a release that says so.
>
> **The cache clear belongs to the migration, not after it.** 8.3.0 drops six
> columns from `users` and 8.3.8 drops `entries.flattr`, and CakePHP keeps each
> table's column list in `tmp/cache/models`. Until that is cleared, every
> request still asks the database for a column that no longer exists and gets a
> 500 — on every page, for everyone logged in. Reload PHP-FPM afterwards.
>
> **8.3.8 also removes data**, not just a column: on an installation grown from
> Saito 4 the `flattr` column holds a marking on every posting that was ever set
> for it — 16,104 of them on the reference install, from 2011 to 2018. Nothing
> reads it and the service shut down, but the migration has no `down()` and
> cannot put it back. If you want those markings, take them out of the backup
> before you run it.

**This is expected, not an error.** If you deploy without the updater — from a
configuration-management tool, say — remember that the database version has to
be set as well, or every request keeps landing on the updater.

## 6. Check

- The front page loads and the footer shows the new version.
- A posting opens and a reply can be written.
- Logging in and out works.
- The administration area opens.
- An uploaded image still displays.
- `logs/error.log` has nothing new in it.

## If it goes wrong

```bash
rm -rf /path/to/forum && tar xzf saito-before-update.tar.gz -C /
gunzip < saito-before-update.sql.gz | mysql -u <user> -p <database>
```

Migrations carry a `down()`, but restoring the backup is faster and leaves less
to reason about. If the update crossed a PHP requirement, put PHP back too —
restoring the code alone leaves a forum that still does not start.

## Web server

On Apache the rewrite rules live in `.htaccess` files, which the tarball
brings along; they are easy to miss when copying, because they are hidden.

On **nginx `.htaccess` does nothing at all** — it is not read, and no warning is
issued. Everything those files express has to exist in the server
configuration instead. See [deployment-debian.md](deployment-debian.md) for a
working setup, and treat a move from Apache to nginx as its own project rather
than a step inside an update.
