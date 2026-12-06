# Check deployments over HTTP, waiting for `ready`

Scaleway reports a deployment whose `composer install` failed as `ready`, with no error anywhere, and the function then answers every Invocation with a `500` ([measured](../probe-results.md#failed-scripts-and-installs)).
Only calling the function shows it.
We therefore ship `scaleway-check`, a dedicated binary that calls a route of the deployed function over HTTP with `ext-curl` and fails unless it answers the expected status.
It uses the `scw` CLI only to resolve `--function` to its domain, and then waits for the function to be `ready`, so that the previous version is not checked by mistake while the new one is being deployed.

A private function needs an `X-Auth-Token` header.
The token is read from `SCALEWAY_FUNCTION_AUTH_TOKEN` only, a variable of the package's tools rather than of the function, so that it stays out of process lists, shell histories and CI logs, and so that every tool calling the function shares it.
The tool follows redirections itself, sending the token to the first origin only, as curl would send it to any origin.

## Considered Options

- Fetching the function's logs from Cockpit on failure: rejected, it needs Cockpit credentials and a query language for a hint the user can get with one documented command.
- Calling the Scaleway API directly instead of `scw`: rejected, it means handling credentials, profiles and regions that `scw` already resolves.
- A `--token` option: rejected, its value would show in the process list, shell histories and CI logs.
- Falling back on `SCW_SECRET_KEY` when no token is set: rejected, the header reaches the Application, which may log it, and that key usually grants much more than `FunctionsPrivateAccess`.

## Consequences

- `--function` needs `scw` installed and configured where the check runs; a full URL needs nothing but `ext-curl`.
- Function names are also compared exactly on our side: Scaleway's `name` filter was measured exact, but is not documented as such, and checking another function would pass for the wrong reason.
- A function in `error` fails the check at once, with its `error_message`, instead of waiting out the timeout.
- The check proves that one route answers, not that the whole application works: the route should go through the Kernel, not be a Static File.
