// A month's water bills as one PDF, one bill per A4 page (App\Services\BillsPdf runs Typst on this).
// The words come from App\Support\BillPrintout, the same as the browser printout: this file only lays them out.
#let data = json(sys.inputs.data)
#let business = data.business

#set document(title: data.title)
#set page(paper: "a4", margin: (x: 1.6cm, y: 1.4cm))
#set text(size: 10pt, font: ("Libertinus Serif", "New Computer Modern"))

#let muted(body) = text(fill: luma(90), size: 9pt, body)
#let label(body) = text(fill: luma(90), size: 8pt, upper(body))

#let letterhead(bill) = grid(
  columns: (1fr, auto),
  gutter: 1em,
  [
    #if data.logo != none { image(data.logo, height: 1.4cm) } else { text(size: 16pt, weight: "bold", business.name) }
    #if business.slogan != none { linebreak(); muted(emph(business.slogan)) }
    #for line in business.lines { linebreak(); muted(line) }
  ],
  align(right)[
    #text(size: 16pt, weight: "bold")[Water bill] \
    #bill.bill_number \
    #muted(bill.month)
    #if bill.estimated { linebreak(); strong[ESTIMATED BILL] }
  ],
)

#let box-cell(title, value, note: none) = block(
  stroke: 0.5pt + luma(180), radius: 3pt, inset: 8pt, width: 100%,
  [#label(title) \ #text(size: 13pt, weight: "bold", value) #if note != none { linebreak(); muted(note) }],
)

#let money-table(heading, rows) = table(
  columns: (1fr, auto),
  stroke: (x, y) => if y == 0 { (bottom: 0.7pt) } else { (bottom: 0.3pt + luma(210)) },
  inset: (x: 4pt, y: 5pt),
  align: (left, right),
  table.header(strong(heading), strong(if heading == "Meter reading" [Value (m³)] else [Amount])),
  ..rows.flatten(),
)

#for (i, bill) in data.bills.enumerate() {
  if i > 0 { pagebreak() }
  letterhead(bill)
  v(0.6em)
  line(length: 100%, stroke: 0.6pt)
  v(0.4em)
  grid(
    columns: (1.4fr, 1fr, 1fr),
    gutter: 8pt,
    box-cell("Total to pay", bill.total_to_pay, note: bill.total_note),
    box-cell("Pay by", bill.pay_by),
    box-cell("Customer number", bill.customer_number, note: "Bill " + bill.bill_number),
  )
  v(0.6em)
  grid(
    columns: (1fr, 1fr, auto, auto),
    gutter: 12pt,
    [#label("Customer") \ *#bill.customer_name* \ #muted(bill.customer_number + if bill.phone != none [ · #bill.phone] else [])],
    [#label("Connection") \ #bill.connection_number#if bill.zone != none [ · #bill.zone]
      #if bill.address != none { linebreak(); muted(bill.address) }
      \ #muted("Meter " + bill.meter_number)],
    [#label("Issued") \ #bill.issued],
    [#label("Due date") \ *#bill.due_date*],
  )
  v(0.6em)
  money-table("Meter reading", (
    ([Previous reading], bill.previous_shown),
    ([#bill.current_label], bill.current_shown),
    ([*Water used*], strong(bill.water_used)),
  ))
  money-table("Charges", (
    ([#bill.water_line], bill.water_charge),
    ([#bill.standing_line], bill.standing_fee),
    ([*Bill total*], strong(bill.bill_total)),
    ([Paid towards this bill], bill.paid),
    ..if bill.credit_covers != none { (([Covered by credit on your account], bill.credit_covers),) } else { () },
    ([*Amount due on this bill*], strong(bill.amount_due)),
  ))
  v(0.4em)
  block(fill: luma(245), inset: 8pt, radius: 3pt, width: 100%, [
    *Account balance today:* #bill.balance \
    #muted[The account balance includes all bills, fees, adjustments and payments, not just this bill.]
    #if bill.estimated [
      #v(4pt) *This bill is estimated* because your meter could not be read (#bill.estimate_basis). Your next actual meter reading will correct it: you will only ever pay for the water you really used.
    ]
    #if bill.paybill != none [
      #v(4pt) Pay by M-Pesa: Paybill *#bill.paybill*, Account *#bill.account*. Your customer number is *#bill.customer_number*.
    ]
  ])
}

#if data.bills.len() == 0 [No bills for #data.month.]
