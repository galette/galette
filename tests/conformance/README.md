# OpenID Connect conformance

Runs the [conformance suite of the OpenID Foundation](https://gitlab.com/openid/conformance-suite)
against a test instance of Galette, with the plans a provider is certified with:

- **Basic**: signing in, tokens, what is sent about members;
- **Config**: discovery;
- **RP-Initiated Logout**: logging out from a site.

The suite plays a site members sign in on, with its own browser. It runs in
containers, removed at the end, and sends nothing outside.

## Running it

Docker Compose, Git, Python 3 and about 2.5 GB for the images are needed.

**Use a throwaway database**: the address of the instance is changed.

```bash
export GALETTE_TESTS=1 DB=pgsql
bin/console galette:seed-fixtures
# containers must be able to reach it: not only on 127.0.0.1
PHP_CLI_SERVER_WORKERS=6 php -S 0.0.0.0:8090 -t galette/webroot tests/router_e2e.php &

tests/conformance/run.sh
```

Set `GALETTE_PORT` for another port than 8090. A plan can be given to run only that one:

```bash
tests/conformance/run.sh 'oidcc-config-certification-test-plan'
```

It takes a little more than two minutes once the images are there. Results, with
every request, are in `tests/tests-data/conformance/results` (or in `results` of
the directory set with `CONFORMANCE_WORK`).

CI runs it when the code involved changes, see `.github/workflows/conformance.yml`.

## Files

| File | Role |
|---|---|
| `run.sh` | Starts everything, runs the plans. The version of the suite is set there |
| `setup.php` | Adds the applications, and tells the browser of the suite what to do on each page |
| `docker-compose.yml`, `nginx.conf.template` | The suite, and Galette over https |
| `expected-failures.json` | Warnings that are choices of Galette, each with its reason |
| `expected-skips.json` | Tests of optional features Galette does not have |

Anything that is not expected fails the run, and so does an expected warning that
no longer happens: remove it from the file.

Some results are `REVIEW`: the suite leaves the page to a human. `setup.php`
checks that the right one is displayed.
