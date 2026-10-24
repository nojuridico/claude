// Adapted from 21st.dev "Complex Data Table" (id 22177, demo "Default", registry name
// "table-20", by felipemenezes098). Description per the tool: "A data table built with
// TanStack Table that combines sorting, column filtering, pagination, row selection, a
// column-visibility toggle, and per-row action menus."
//
// Adaptation:
// - The original ("Table20") was a fully static demo: a hardcoded `Payment` type, a
//   hardcoded 8-row dataset, and a hardcoded `columns` array (customer/email/status/amount
//   plus a "select" checkbox column and an "actions" dropdown column) baked directly into
//   the component. Rebuilt as the generic `<DataTable columns={columns} data={data} />`
//   shell — TanStack Table's own recommended reusable pattern — so Task 6 can supply its own
//   `ColumnDef[]` and rows, including any select-column checkbox or per-row action menu it
//   needs, built from this project's own `Button`/`DropdownMenu*`/`Badge` primitives the same
//   way the original demo did inline.
// - The demo's registry dependencies (`table-20-utils/button`, `table-20-utils/input`,
//   `table-20-utils/dropdown-menu`, `table-20-utils/table`, plus `table-20-utils/badge` and
//   `table-20-utils/checkbox`, referenced by its column defs) were bespoke copies bundled
//   with the submission. Swapped for this project's real `@/components/ui/button`,
//   `@/components/ui/input`, `@/components/ui/dropdown-menu`, `@/components/ui/table` (all
//   already installed, Task 2). No `checkbox.tsx` exists in this project, and adding one is
//   out of this task's scope (only `kpi-card.tsx`/`data-table.tsx` may be created) — so
//   row-selection UI (and any Badge-based status cells) is left to the consumer's own column
//   definitions rather than built into this shell.
// - The demo's `DropdownMenuTrigger` used a `render={<Button .../>}` prop — a Base UI API
//   this project's `dropdown-menu.tsx` (built on Radix via the unified `radix-ui` package)
//   doesn't expose. Swapped for the standard Radix `asChild` pattern already used elsewhere
//   in this project for the column-visibility toggle.
// - Row hover recolored to the brief's explicit `hover:bg-muted` (the shared `table.tsx`
//   primitive's own default is `hover:bg-muted/50`; overridden per body-row here since a
//   dense, interactive data table wants the fuller-strength hover).
// - Selected-row background recolored to `bg-accent` (primitive default:
//   `data-[state=selected]:bg-muted`).
// - Table header left as-is: the original source doesn't add any background to
//   `<TableHeader>`, and the header row's separator already comes from `border-border` via
//   this project's global `* { @apply border-border }` base rule (globals.css) — nothing to
//   adapt there.
// - Body cell vertical padding set to `py-3` (docs/design-system-guide.md: "Table cell
//   vertical padding — 12px — py-3"), overriding the shared `table.tsx` primitive's default
//   `p-2`.
// - Added optional `searchColumnId`/`searchPlaceholder` props (the filter Input only renders
//   when `searchColumnId` is supplied) and `enableColumnVisibility` (defaults to true) so
//   callers that don't need those toolbar pieces can opt out, since the original always
//   rendered both hardcoded to a "customer" column.
// - New dependency: `@tanstack/react-table`. The tool's own `get_component` response listed
//   `npmDependencies` as only `@radix-ui/react-slot`, `class-variance-authority`,
//   `lucide-react`, `@radix-ui/react-checkbox`, `@radix-ui/react-dropdown-menu` — it did NOT
//   list `@tanstack/react-table`, even though the component source imports directly from it.
//   Installed via `npm install @tanstack/react-table` regardless of that omission (confirmed
//   the actual package name from the import statement, not assumed).
//
// Exports:
//   <DataTable
//     columns={columns}                        // ColumnDef<TData, TValue>[], required — same
//                                               // TanStack Table columns API as upstream;
//                                               // define your own "select"/"actions" columns
//                                               // here if needed
//     data={rows}                              // TData[], required
//     searchColumnId="customer"                // optional, enables the filter Input for this column id
//     searchPlaceholder="Filter customers..."  // optional
//     enableColumnVisibility                   // optional, default true
//     pageSize={10}                            // optional, default 10
//     className                                // optional, merged onto the root wrapper
//   />

"use client"

import * as React from "react"
import {
  type ColumnDef,
  type ColumnFiltersState,
  type RowSelectionState,
  type SortingState,
  type VisibilityState,
  flexRender,
  getCoreRowModel,
  getFilteredRowModel,
  getPaginationRowModel,
  getSortedRowModel,
  useReactTable,
} from "@tanstack/react-table"
import {
  ChevronLeftIcon,
  ChevronRightIcon,
  SlidersHorizontalIcon,
} from "lucide-react"

import { cn } from "@/lib/utils"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table"

export interface DataTableProps<TData, TValue> {
  /** Column definitions, same shape as upstream TanStack Table's `ColumnDef[]`. */
  columns: ColumnDef<TData, TValue>[]
  data: TData[]
  /** Column id to filter via the toolbar's search Input. Omit to hide the input. */
  searchColumnId?: string
  searchPlaceholder?: string
  /** Shows the "Columns" visibility-toggle dropdown. Defaults to true. */
  enableColumnVisibility?: boolean
  /** Initial page size. Defaults to 10. */
  pageSize?: number
  className?: string
}

export function DataTable<TData, TValue>({
  columns,
  data,
  searchColumnId,
  searchPlaceholder = "Filter...",
  enableColumnVisibility = true,
  pageSize = 10,
  className,
}: DataTableProps<TData, TValue>) {
  const [sorting, setSorting] = React.useState<SortingState>([])
  const [columnFilters, setColumnFilters] = React.useState<ColumnFiltersState>([])
  const [columnVisibility, setColumnVisibility] = React.useState<VisibilityState>({})
  const [rowSelection, setRowSelection] = React.useState<RowSelectionState>({})

  const table = useReactTable({
    data,
    columns,
    state: { sorting, columnFilters, columnVisibility, rowSelection },
    onSortingChange: setSorting,
    onColumnFiltersChange: setColumnFilters,
    onColumnVisibilityChange: setColumnVisibility,
    onRowSelectionChange: setRowSelection,
    getCoreRowModel: getCoreRowModel(),
    getSortedRowModel: getSortedRowModel(),
    getFilteredRowModel: getFilteredRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    initialState: { pagination: { pageSize } },
  })

  const searchColumn = searchColumnId ? table.getColumn(searchColumnId) : undefined

  return (
    <div className={cn("flex w-full flex-col gap-3", className)}>
      {(searchColumn || enableColumnVisibility) && (
        <div className="flex items-center gap-2">
          {searchColumn && (
            <Input
              placeholder={searchPlaceholder}
              value={(searchColumn.getFilterValue() as string) ?? ""}
              onChange={(event) => searchColumn.setFilterValue(event.target.value)}
              className="max-w-xs"
            />
          )}
          {enableColumnVisibility && (
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button variant="outline" size="sm" className="ml-auto">
                  <SlidersHorizontalIcon />
                  Columns
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                {table
                  .getAllColumns()
                  .filter((column) => column.getCanHide())
                  .map((column) => (
                    <DropdownMenuCheckboxItem
                      key={column.id}
                      className="capitalize"
                      checked={column.getIsVisible()}
                      onCheckedChange={(value) => column.toggleVisibility(!!value)}
                    >
                      {column.id}
                    </DropdownMenuCheckboxItem>
                  ))}
              </DropdownMenuContent>
            </DropdownMenu>
          )}
        </div>
      )}

      <div className="overflow-hidden rounded-lg border border-border">
        <Table>
          <TableHeader>
            {table.getHeaderGroups().map((headerGroup) => (
              <TableRow key={headerGroup.id}>
                {headerGroup.headers.map((header) => (
                  <TableHead key={header.id}>
                    {header.isPlaceholder
                      ? null
                      : flexRender(header.column.columnDef.header, header.getContext())}
                  </TableHead>
                ))}
              </TableRow>
            ))}
          </TableHeader>
          <TableBody>
            {table.getRowModel().rows.length ? (
              table.getRowModel().rows.map((row) => (
                <TableRow
                  key={row.id}
                  data-state={row.getIsSelected() ? "selected" : undefined}
                  className="hover:bg-muted data-[state=selected]:bg-accent"
                >
                  {row.getVisibleCells().map((cell) => (
                    <TableCell key={cell.id} className="py-3">
                      {flexRender(cell.column.columnDef.cell, cell.getContext())}
                    </TableCell>
                  ))}
                </TableRow>
              ))
            ) : (
              <TableRow>
                <TableCell
                  colSpan={columns.length}
                  className="h-20 py-3 text-center text-muted-foreground"
                >
                  No results.
                </TableCell>
              </TableRow>
            )}
          </TableBody>
        </Table>
      </div>

      <div className="flex items-center justify-between gap-4">
        <span className="text-sm text-muted-foreground">
          {table.getFilteredSelectedRowModel().rows.length} of{" "}
          {table.getFilteredRowModel().rows.length} row(s) selected.
        </span>
        <div className="flex items-center gap-1">
          <Button
            variant="outline"
            size="icon-sm"
            onClick={() => table.previousPage()}
            disabled={!table.getCanPreviousPage()}
            aria-label="Previous page"
          >
            <ChevronLeftIcon />
          </Button>
          <Button
            variant="outline"
            size="icon-sm"
            onClick={() => table.nextPage()}
            disabled={!table.getCanNextPage()}
            aria-label="Next page"
          >
            <ChevronRightIcon />
          </Button>
        </div>
      </div>
    </div>
  )
}

export default DataTable
