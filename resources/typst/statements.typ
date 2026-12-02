// Account statements as one PDF, each customer starting on a new page (App\Services\StatementsPdf).
// The words come from App\Support\StatementPrintout, the same as the browser printout: this file only lays them out.
#import "common.typ": *
#show: setup

#for (i, s) in data.statements.enumerate() {
  if i > 0 { pagebreak() }
  // A long statement runs over several pages: each carries the customer, so a loose page is never anonymous.
  set page(footer: context [
    #set text(size: 8pt, fill: luma(90))
    #s.customer_name · #s.customer_number #h(1fr) Statement as at #data.as_at
  ])
  letterhead([Account statement], (s.customer_number, muted("As at " + data.as_at)))
  v(0.6em)
  line(length: 100%, stroke: 0.6pt)
  v(0.4em)
  grid(
    columns: (1fr, auto),
    gutter: 12pt,
    [#label("Customer") \ *#s.customer_name* #if s.phone != none { linebreak(); muted(s.phone) }],
    align(right)[#label("Account balance today") \ #text(size: 13pt, weight: "bold", s.balance) #s.balance_word],
  )
  v(0.6em)
  table(
    columns: (auto, 1fr, auto, auto, auto, auto),
    stroke: (x, y) => if y == 0 { (bottom: 0.7pt) } else { (bottom: 0.3pt + luma(210)) },
    inset: (x: 4pt, y: 4pt),
    align: (left, left, left, right, right, right),
    table.header(strong[Date], strong[Entry], strong[Reference], strong[Charged], strong[Paid], strong[Balance]),
    ..s.entries.map(e => (
      text(weight: "bold", e.date),
      [#e.entry #if e.connection != none { linebreak(); muted(e.connection) }],
      if e.reference != none { text(size: 9pt, e.reference) } else [—],
      if e.charged != none { e.charged } else [—],
      if e.paid != none { e.paid } else [—],
      e.balance,
    )).flatten(),
  )
  if s.entries.len() == 0 { muted[No account activity yet.] }
}

#if data.statements.len() == 0 [No statements.]
