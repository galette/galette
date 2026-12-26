# Translatable strings are extracted, and MO files compiled, by console commands
CONSOLE = ../../bin/console

all : extract mo

extract :
	$(CONSOLE) dev:extract

mo :
	$(CONSOLE) dev:compile-locales

.PHONY : all extract mo
