# Introduction {#mainpage}

Galette is an open source web application for membership and contribution management, specially designed for non-profit organizations.

- [Contributing code](@ref development): how to change Galette itself;
- [Plugin development](@ref plugins): how to write a plugin;
- [Upgrading plugins to Galette 2.0](@ref upgrade20): what plugins must change.

The rest of this site describes the classes of Galette, from the comments of its code.

## Generating this documentation

It can be generated using [Doxygen](https://www.doxygen.nl/).

A file named `Doxyfile` is provided in the sources to automate the process.
To generate the documentation, just run from `galette/docs` (current) directory:

`$ make html`

HTML files will be generated into `apidocs` directory.

API documentation is built by Read the Docs through a webhook;
you can see it at: https://apidoc.galette.eu
