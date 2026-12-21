/** Where a date reminder is acted on: the employee, or the employee's Documents tab for a document expiry. */
export const reminderPath = (r: { type: string; employee_id?: string; employee?: { id: string } | null }) =>
  `/employees/${r.employee?.id ?? r.employee_id}${r.type === 'document_expiry' ? '?tab=documents' : ''}`
