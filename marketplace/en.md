# OCN Import and Export

## Short description

Check supplier price lists and update your catalog from XML, YML, XLSX and CSV.

## Description

Use the visual builder to merge two supplier files by SKU, select the lowest price and add a markup. Inspect each step and compare the result with your catalog before applying changes. The builder requires 64-bit PHP. Schedule checks across multiple sources. You can allow automatic updates for a single supplier with limits. The REST API is off by default. Import rollback does not undo API writes. Simple mode opens by default.

Export products, map supplier fields and compare prices and stock before writing changes. Use XML for category trees. Save a supplier profile to schedule checks over HTTPS or SFTP. By default, catalog changes require confirmation. You can authorize a supplier task to update prices and stock for up to 100 products per run.

Stream large XLSX exports, use a two-sheet template and manage product download assignments. Changing assignments affects access to files for past orders across all stores.

Start with two simple products in Prices and stock mode. XML and YML files must use UTF-8, omit DTDs and stay within 8 MiB. Supplier price lists require 64-bit PHP. Scheduled downloads require cURL. Use OCN YML for a public product feed.

**Compatibility**

Extension version 1.8.0. Minimum and tested OpenCart version is 4.1.0.4. Requires PHP 8.1 or later.

**Before installation**

Incorrect mappings can overwrite prices and quantities across many products. Restoring the extension package does not undo imports. Check the results for every store. Make an independent backup of the files and database. Test the extension on a test store first. Before changing a live store, confirm that you have completed these checks and understand the consequences.

You use this software at your own risk. The author accepts no liability whatsoever.

[Documentation in Russian](https://opencart.name/build/exchange) · [GitHub](https://github.com/ruOpenCart/ocn-exchange) · [Release 1.8.0](https://github.com/ruOpenCart/ocn-exchange/releases/tag/v1.8.0)
