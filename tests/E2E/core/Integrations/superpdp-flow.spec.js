/**
 * Browser coverage for the SuperPDP e-invoice provider flow.
 * Mirrors tests/Feature/Core/SuperPdpFlowTest.php via the shared einvoiceFlowSuite.
 */

import { einvoiceFlowSuite } from '../../support/einvoice-flow.js';

einvoiceFlowSuite({
  provider: 'superpdp',
  driver: 'superpdp',
  endpointField: 'invoice_endpoint',
  editFormFields: ['client_id', 'client_secret'],
  credMarker: 'prod-client-id',
  payload: {
    label: 'SuperPDP',
    enabled: '0',
    auth_type: 'oauth2',
    client_id: 'prod-client-id',
    client_secret: 'prod-secret',
  },
});
