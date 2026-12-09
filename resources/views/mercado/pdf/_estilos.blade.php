@php($marca = preg_match('/^#[0-9a-fA-F]{6}$/', (string) config('empresa.color')) ? config('empresa.color') : '#1f5fbf')
<style>
body { font-family: DejaVu Sans, sans-serif; font-size: {{ $tamano ?? 10 }}px; color: #15202d; }
h1 { font-size: 17px; color: #13243a; margin: 0 0 4px; }
h2 { font-size: 13px; color: #13243a; margin: 16px 0 6px; border-bottom: 2px solid {{ $marca }}; padding-bottom: 3px; }
.subtitle { color: #556273; margin-bottom: 12px; font-size: 9px; }
table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
th, td { border: 1px solid #d8dee6; padding: 5px 7px; text-align: left; vertical-align: top; }
th { background: #13243a; color: #fff; }
td.n { text-align: right; white-space: nowrap; }
.stats { display: table; width: 100%; margin-bottom: 12px; }
.stat-box { display: table-cell; text-align: center; padding: 7px; border: 1px solid #d8dee6; color: #556273; }
.stat-num { font-size: 14px; font-weight: bold; color: #13243a; }
.row-half { display: table; width: 100%; }
.col-half { display: table-cell; width: 50%; padding-right: 8px; vertical-align: top; }
.footer { margin-top: 16px; font-size: 8px; color: #8a96a6; }
</style>
