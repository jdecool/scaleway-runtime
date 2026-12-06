# Deploy code with `scw`, leaving the configuration to Terraform

A first deployment needed Terraform code, and every redeployment chained `scaleway-package`, `terraform apply` or `scw`, and `scaleway-check` by hand.
We therefore ship `scaleway-deploy`, a binary that packages the Application, checking its Platform Requirements against `--runtime`, deploys the zip with `scw function deploy`, waits for the function to be `ready`, and optionally runs a Deployment Check.
It reuses `scw`, as `scaleway-check` does, to look the function up and to follow its status.

It deploys code only.
It creates the function when none has that name, and always sets its handler to `handler.handle`, the one `scaleway-init` writes, but it never changes the rest of the Function Configuration: environment variables, secrets, CRON triggers, custom domains, memory, scaling and runtime stay with Terraform or the console.
A function managed by Terraform can thus be redeployed with it without drifting from Terraform's state.

## Considered Options

- Calling the Scaleway API directly: rejected, it means handling credentials, profiles, regions, the upload and the polling that `scw` already does.
- Managing environment variables, secrets and triggers from the command: rejected, it needs a configuration file that reinvents Terraform, and drifts from its state when both are used.
- Changing the runtime of a function whose runtime differs from `--runtime`: rejected, it is a configuration change, and on Scaleway it can delete the function's CRON triggers.
- A `--handler` option: rejected, the runtime only works with the Handler `scaleway-init` writes.

## Consequences

- `scw` must be installed and authenticated where `scaleway-deploy` runs.
- A function found by the lookup is always deployed in its own namespace: without that, `scw function deploy` would create a second function in a namespace named after it.
- A function created by `scaleway-deploy` has no environment variables nor secrets: the command lists those to set, and never reads them from `.env` files.
- The handler of an existing function is set before the deployment, which applies it; the handler of a created function is set once it is `ready`, which redeploys it.
- The command relies on `scw function deploy` returning only once the new version is `ready` ([measured](../probe-results.md#deploying-with-scw)), so that the readiness poll and the Deployment Check never see the previous one, which stays `ready` for a few seconds after a deployment starts ([measured](../probe-results.md#deployment-status)).
  Should `scw` stop waiting, the command would have to tell the new version from the previous one before trusting `ready`.
- `scw function deploy` writes its workflow steps on stdout before its JSON, even with `-o json`: the command reads the JSON from the last line.
