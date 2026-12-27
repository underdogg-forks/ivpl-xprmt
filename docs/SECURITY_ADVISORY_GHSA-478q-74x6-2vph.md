# GHSA-478q-74x6-2vph: Reflected XSS via invoice/quote id URL segment
Implementation: Cast invoice_id/quote_id to int in Invoices::view() and Quotes::view() before echoing into inline JavaScript.
