/**
 * Browser coverage for the Qonto e-invoice provider flow.
 * Mirrors tests/Feature/Core/QontoFlowTest.php via the shared einvoiceFlowSuite.
 */

import { einvoiceFlowSuite } from '../../support/einvoice-flow.js';

einvoiceFlowSuite({
  provider: 'qonto',
  driver: 'qonto',
  endpointField: 'client_invoices_endpoint',
  editFormFields: ['access_token'],
  credMarker: null,
  payload: {
    label: 'Qonto',
    enabled: '0',
    auth_type: 'bearer',
    access_token: 'prod-access-token',
  },
});
