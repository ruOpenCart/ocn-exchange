# OCN Import and Export

## Short description

Check supplier price lists and update your catalog from XML, YML, XLSX and CSV.

## Description

Export products, map supplier fields and compare prices and stock before writing changes. Use XML for category trees. Save a supplier profile to schedule checks over HTTPS or SFTP. Catalog changes require confirmation.

Start with two simple products in Prices and stock mode. XML and YML files must use UTF-8, omit DTDs and stay within 8 MiB. Supplier price lists require 64-bit PHP. Scheduled downloads require cURL. Use OCN YML for a public product feed.

**Compatibility**

Extension version 1.5.0. Minimum and tested OpenCart version is 4.1.0.4. Requires PHP 8.1 or later.

**Before installation**

Incorrect mappings can overwrite prices and quantities across many products. Restoring the extension package does not undo imports. Check the results for every store. Make an independent backup of the files and database. Test the extension on a test store first. Before changing a live store, confirm that you have completed these checks and understand the consequences.

You use this software at your own risk. The author accepts no liability whatsoever.

[Documentation in Russian](https://opencart.name/build/exchange) · [GitHub](https://github.com/ruOpenCart/ocn-exchange) · [Release 1.5.0](https://github.com/ruOpenCart/ocn-exchange/releases/tag/v1.5.0)
