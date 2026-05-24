# deploy-tools

Post-deployment sanity checks shared across SHbyJM ecosystem sites
(KM Toiture, NETCOM, Esc'Appart, future sites).

Read-only, offline-safe, **non-blocking** — warnings surface in the deploy
log but the deploy never aborts because of a check.

## Usage

In the site's `deploy.sh`, add a clone-or-pull block at the top:

```bash
DEPLOY_TOOLS_DIR="${HOME}/deploy-tools"
if [ ! -d "$DEPLOY_TOOLS_DIR" ]; then
    echo "[INFO] Cloning deploy-tools..."
    git clone https://github.com/meniloss/deploy-tools.git "$DEPLOY_TOOLS_DIR"
else
    echo "[INFO] Updating deploy-tools..."
    git -C "$DEPLOY_TOOLS_DIR" pull --quiet
fi
```

…and a source + run block at the very end, after every deploy step has
finished:

```bash
export DEPLOY_SITE_DIR="$(pwd)/symfony"    # adapt to your layout
source "$DEPLOY_TOOLS_DIR/deploy-checks.sh"
run_all_checks
```

That's it. The checks always exit 0 regardless of outcome.

### Configuration

Set environment variables before sourcing if you want to override defaults:

| Variable                         | Default       | Effect                                                  |
| -------------------------------- | ------------- | ------------------------------------------------------- |
| `DEPLOY_SITE_DIR`                | `$(pwd)`      | Symfony project root (where `.env.local`, `vendor/`, `bin/console` live) |
| `MESSENGER_BACKLOG_THRESHOLD`    | `100`         | Pending `messenger_messages` rows above which `check_messenger_backlog` warns |

## Current checks

| Check                              | Warns when…                                                                                  |
| ---------------------------------- | -------------------------------------------------------------------------------------------- |
| `check_env_local_exists`           | `.env.local` is missing in `$DEPLOY_SITE_DIR`                                                |
| `check_meta_capi_consistency`      | `META_CAPI_ENABLED=1` but `META_CAPI_ACCESS_TOKEN` is empty                                  |
| `check_meta_pixel_consistency`     | `META_PIXEL_ENABLED=1` but `META_PIXEL_ID` is empty                                          |
| `check_var_log_writable`           | `var/log/` is missing or not writable by the deploy user                                     |
| `check_bundles_published`          | At least one `vendor/shbyjm/*` bundle that ships public assets has no entry in `public[/_html]/bundles/` |
| `check_migrations_up_to_date`      | `doctrine:migrations:status` reports `New Migrations` > 0                                    |
| `check_messenger_backlog`          | `SELECT COUNT(*) FROM messenger_messages` ≥ `MESSENGER_BACKLOG_THRESHOLD`                    |
| `check_cron_workers`               | `crontab -l` is readable and does not mention `messenger:consume async` or `messenger:consume conversion_tracking` |

Checks that cannot be evaluated (missing tooling, no DB connection,
non-existent table, restricted shell) emit an `[INFO]` line and are
not counted as warnings.

## Output

Each check prints one line:

```
  [OK]    label                              short context
  [WARN]  label                              actionable message
  [INFO]  label                              observed state, not a problem
```

Followed by a summary:

```
  3 warning(s) over 8 checks  (deployment did not abort — review above)
```

Colors are emitted only when stdout is a TTY (cron output stays clean).

## Adding a new check

Write a function `check_xxx()` that prints **one** line via `print_check`
and returns one of:

| Return | Level | Counted as warning? |
| ------ | ----- | ------------------- |
| `0`    | OK    | No                  |
| `1`    | WARN  | **Yes**             |
| `2`    | INFO  | No                  |

Keep checks fast (no network, no DB writes) and tolerant of missing
preconditions — degrade to `INFO` rather than `WARN` when a check
cannot run.

Register the new function at the bottom of `run_all_checks()` in the
order you want it printed.

### Conventions

- Read configuration from `$DEPLOY_SITE_DIR` and `.env.local` (via the
  internal `_read_env_var` helper).
- Never mutate any state. Never call out to the network.
- Use the `_detect_php_bin` helper when you need to invoke
  `bin/console` (PlanetHoster cPanel paths are searched first).

## License

MIT. See `LICENSE`.
