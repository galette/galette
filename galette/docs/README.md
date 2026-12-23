# Make Galette your own {#mainpage}

Galette is a free web application to manage the members and contributions of associations. Fix it, improve it, or add what you miss with a plugin.

- [Contributing code](@ref development)<br>
  Change Galette itself, from the first run to the pull request.
- [Plugin development](@ref plugins)<br>
  Add features to Galette without changing its code.
- [Upgrading plugins to 2.0](@ref upgrade20)<br>
  What a plugin has to change to work with Galette 2.0.
- <a href="annotated.html">Classes</a><br>
  Every class of Galette, from the comments of its code.

## Generating this documentation

It can be generated using [Doxygen](https://www.doxygen.nl/).

A file named `Doxyfile` is provided in the sources to automate the process.
To generate the documentation, just run from `galette/docs` (current) directory:

`$ make html`

HTML files will be generated into `apidocs` directory.

API documentation is built by Read the Docs through a webhook;
you can see it at: https://apidoc.galette.eu
