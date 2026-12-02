// What every PDF made on the server shares (App\Support\Typst copies this next to the layout): page, type,
// small helpers and the letterhead. The data (sys.inputs.data) always carries `business` and `logo`.
#let data = json(sys.inputs.data)
#let business = data.business

#let muted(body) = text(fill: luma(90), size: 9pt, body)
#let label(body) = text(fill: luma(90), size: 8pt, upper(body))

#let setup(body) = {
  set document(title: data.title)
  set page(paper: "a4", margin: (x: 1.6cm, y: 1.4cm))
  set text(size: 10pt, font: ("Libertinus Serif", "New Computer Modern"))
  body
}

// The business on the left; on the right, what this document is (`title`) and its references (`lines`).
#let letterhead(title, lines) = grid(
  columns: (1fr, auto),
  gutter: 1em,
  [
    #if data.logo != none { image(data.logo, height: 1.4cm) } else { text(size: 16pt, weight: "bold", business.name) }
    #if business.slogan != none { linebreak(); muted(emph(business.slogan)) }
    #for line in business.lines { linebreak(); muted(line) }
  ],
  align(right)[
    #text(size: 16pt, weight: "bold", title)
    #for line in lines { linebreak(); line }
  ],
)
