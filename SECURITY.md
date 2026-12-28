# Security Policy

## Reporting a Vulnerability

Please report security issues privately, using the "Report a vulnerability" button of the [Security tab](https://github.com/galette/galette/security) of the repository.

Do not open a public issue or pull request for a vulnerability.

## Supported Versions

Security fixes are released for the latest stable version only.

## How Reports Are Handled

Each report is reviewed by the maintainers, who assess its severity using CVSS. The score proposed in the report is a starting point; the final severity is ours to set.

| Severity        | Handling                                                                                                                              |
|-----------------|---------------------------------------------------------------------------------------------------------------------------------------|
| Critical, High  | Fixed in a release; advisory published along with the release, a CVE is requested.                                                    |
| Medium          | Fixed in a release; advisory published along with the release, without a CVE.                                                         |
| Low             | Handled as a regular bug: the advisory is closed, we open an issue if a fix is still needed, and the fix ships with the next release. |

Reporters are credited on published advisories.

Release notes, announcements and advisories only describe security issues in general terms, without any proof of concept. Update as soon as a release that fixes security issues is available.
