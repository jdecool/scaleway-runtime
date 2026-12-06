# Deployment

Deploy the code with `scaleway-deploy`, and manage the function's configuration with Terraform or the console.

## Deploying with `scaleway-deploy`

`scaleway-deploy` packages the Application, deploys the zip to a Scaleway function through the [`scw` CLI](https://github.com/scaleway/scaleway-cli), creating the function when it does not exist, and waits for it to be `ready` ([ADR 0012](adr/0012-deploy-code-with-scw-leaving-the-configuration-to-terraform.md)):

```sh
vendor/bin/scaleway-deploy --function=<function name> --runtime=php85 --check=/<route>
```

| Option | Default | Meaning |
| --- | --- | --- |
| `--function=<name>` | required | The Scaleway function to deploy, created when it does not exist. |
| `--runtime=<runtime>` | required | Its Function Runtime, `php84` or `php85`: the local PHP version is never used to guess it. |
| `--namespace=<namespace>` | none | The name of an existing namespace, to narrow the lookup and to create the function in. |
| `--region=<region>` | `scw`'s default | The region of the function. |
| `--check=/<path>` | none | A route to run a [Deployment Check](#deployment-check) on once the function is `ready`. |

`scw` must be installed and authenticated where it runs, as for `scaleway-check --function`.
Step by step, it:

1. looks the function up by its exact name, narrowed by `--namespace` and `--region`, and fails when several functions match, listing them;
2. packages the Application into a temporary zip as [`scaleway-package --runtime`](packaging.md) does, so an unmet [Platform Requirement](compatibility-check.md) stops it before anything changes on Scaleway;
3. deploys the zip with `scw function deploy`, in the namespace of the function it found, which returns once the new version is `ready`, about 2 minutes later ([measured](probe-results.md#deploying-with-scw));
4. sets the handler to `handler.handle` when the function has another one;
5. waits up to 5 minutes for the function to be `ready`, failing at once when it is in `error`;
6. with `--check`, runs a Deployment Check on the route, with the defaults of `scaleway-check` and its [`SCALEWAY_FUNCTION_AUTH_TOKEN`](#private-functions) for a private function.

It prints one progress line per step on stderr, and on success `Deployed <function> (<runtime>) to https://<domain>` on stdout.
Every failure exits with `1`, with its reason, and the output of `scw` when it failed.

It deploys code only.
A function it creates has no environment variables nor secrets: it reminds you to set `APP_SECRET`, `SCALEWAY_HOST`, and `SCALEWAY_CRON_SECRET` for Command Invocations ([Environment variables](configuration.md#environment-variables)), and never reads them from `.env` files.
Without `--namespace`, `scw` creates the function in a namespace named after it.
It refuses to deploy to a function whose runtime differs from `--runtime`: changing the runtime is a configuration change, which can delete the function's CRON triggers.

## Terraform for the Function Configuration

The Function Configuration (runtime, environment variables, secrets, CRON triggers, custom domains, memory, scaling) belongs to Terraform or the console: `scaleway-deploy` never changes it, except for setting the handler to `handler.handle`.
So a function created by Terraform can be redeployed with `scaleway-deploy` without drifting from Terraform's state, while Terraform keeps applying configuration changes.

[example/terraform](../example/terraform/main.tf) deploys the [example application](../example) with its `php85` runtime, `handler.handle`, `APP_ENV=prod`, the `APP_SECRET` and `SCALEWAY_CRON_SECRET` secrets, an optional `SCALEWAY_HOST`, a CRON trigger calling `POST /` and one running a command.
Its [README](../example/README.md#deploy-it) gives the commands.
That Terraform code was written against the `scaleway/scaleway` provider v2.92 documentation, and applied, redeployed and destroyed on 2026-12-06.

Terraform deploys the zip it is given again only when the zip's hash changes: redeploy with `scaleway-deploy`, or by running `scaleway-package` again, then `terraform apply`.
Replacing a function, for instance to change its `runtime`, deletes its CRON triggers on Scaleway's side: give them a `lifecycle { replace_triggered_by = [scaleway_function.<name>.id] }`, as the example does, so the same apply recreates them.

## Composer at deploy time

Scaleway runs `composer install --no-dev` in the function's directory when the zip holds a `composer.json` at its root, replacing any shipped `vendor/`.
Every locked package must therefore be downloadable from Scaleway, and the function's environment variables are not available to Composer scripts.
The lock must also install on the function's runtime: set `config.platform.php` in `composer.json` to its PHP version (`8.4` for `php84`, `8.5` for `php85`) so that `composer update` resolves for it.
`config.platform` only steers Composer's resolution: run the [compatibility check](compatibility-check.md), or package with `--runtime`, to check the lock against what Scaleway provides.
A failing install or script does not fail the deployment, and Scaleway serves the new code anyway, never the previous version ([measured](probe-results.md#failed-scripts-and-installs)):

- a failing script runs once `vendor/` and its autoloader are complete, so the new code works, without what the script should have done (a warmed cache, generated files...);
- a failing install, from a package Scaleway cannot download or a platform requirement its runtime does not meet, leaves no `vendor/` at all: every Invocation answers a `500`, the first one of each instance logging `Failed to open stream` for `vendor/autoload.php` on stdout, the next ones `Class "JDecool\ScalewayRuntime\Handler" not found` on stderr.

Neither shows anywhere: the function is `ready`, its `error_message` and `build_message` stay empty, and Composer's output reaches neither Cockpit nor `scw`.
So run a [Deployment Check](#deployment-check) after each deploy, or deploy with `scaleway-deploy --check`, and check the function's [logs](logs.md) if it fails.

Keep deploy-time scripts to what the application can do without, as a cache warmup the first Invocation redoes, and run whatever it needs at runtime instead.

## Deployment Check

`scaleway-check` calls a route of the deployed function and fails unless it answers the expected status, retrying until a timeout ([ADR 0011](adr/0011-check-deployments-over-http-waiting-for-ready.md)):

```sh
vendor/bin/scaleway-check --function=<function name> /<route>
vendor/bin/scaleway-check https://<domain>/<route>
```

With `--function`, the `scw` CLI resolves the function's domain, and the check waits for the function to be `ready` first, so that it does not check the previous version while the new one is being deployed.
Narrow the lookup with `--namespace=<namespace name>` or `--region=<region>` when several functions have that name; a full URL needs no `scw`.
Pick a route that goes through the Application, not a [Static File](static-files.md), which answers even when `vendor/` is missing.

| Option | Default | Meaning |
| --- | --- | --- |
| `--status=<code>` | `200` | The HTTP status that counts as a success. |
| `--method=<method>` | `GET` | The HTTP method, sent without body. |
| `--timeout=<seconds>` | `60` | Overall budget, the wait for `ready` included. |
| `--interval=<seconds>` | `2` | Delay between two attempts, and between two status polls. |
| `--request-timeout=<seconds>` | `10` | Maximum duration of one attempt. |

On success, it prints for instance `200 from https://<domain>/health after 3 attempts` and exits with `0`.
Otherwise it exits with `1`, printing the last status and the first 2 KiB of its body on stderr.
Redirections are followed, up to 10, and TLS certificates are always verified.

### Private functions

A private function answers `403` without an `X-Auth-Token` header.
Set the `SCALEWAY_FUNCTION_AUTH_TOKEN` environment variable where the check runs, to the secret key of an IAM API key granted `FunctionsPrivateAccess` ([Scaleway documentation](https://www.scaleway.com/en/docs/serverless-functions/how-to/secure-a-function/)):

```sh
SCALEWAY_FUNCTION_AUTH_TOKEN=<secret key> vendor/bin/scaleway-check --function=<function name> /<route>
```

There is no option for it, so that it stays out of shell histories and CI logs, and the `scw` credentials are never used instead.
It is only sent to the origin of the first request: a redirection to another domain is followed without it.
