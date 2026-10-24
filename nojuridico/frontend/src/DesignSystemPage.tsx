import React from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import { Button } from './components/ui/button';
import { Input } from './components/ui/input';
import { Card, CardContent, CardHeader, CardTitle } from './components/ui/card';
import { Badge } from './components/ui/badge';
import { Separator } from './components/ui/separator';
import { Avatar, AvatarFallback } from './components/ui/avatar';
import { Skeleton } from './components/ui/skeleton';
import {
  Tabs,
  TabsContent,
  TabsList,
  TabsTrigger,
} from './components/ui/tabs';
import { StatusBadge } from './components/ui/status-badge';
import { KpiCard } from './components/ui/kpi-card';
import { SidebarNavGroup } from './components/ui/sidebar-nav-group';
import { DataTable } from './components/ui/data-table';

const TYPE_SCALE = [
  ['text-xs', '12px / 16px'],
  ['text-sm', '14px / 20px'],
  ['text-base', '16px / 24px'],
  ['text-lg', '18px / 28px'],
  ['text-xl', '20px / 28px'],
  ['text-2xl', '24px / 32px'],
  ['text-3xl', '30px / 36px'],
] as const;

const SWATCHES = [
  ['background', 'bg-background border border-border'],
  ['foreground', 'bg-foreground'],
  ['card', 'bg-card border border-border'],
  ['primary', 'bg-primary'],
  ['secondary', 'bg-secondary border border-border'],
  ['muted', 'bg-muted'],
  ['accent', 'bg-accent border border-border'],
  ['destructive', 'bg-destructive'],
  ['success', 'bg-success'],
  ['warning', 'bg-warning'],
  ['info', 'bg-info'],
] as const;

interface DocumentRow {
  nome: string;
  status: string;
}

const documentColumns: ColumnDef<DocumentRow>[] = [
  { accessorKey: 'nome', header: 'Documento' },
  { accessorKey: 'status', header: 'Status' },
];

const documentRows: DocumentRow[] = [
  { nome: 'Termo de Confidencialidade', status: 'Em execução' },
  { nome: 'Contrato de Prestação de Serviços', status: 'Finalizado' },
];

const DesignSystemPage: React.FC = () => {
  return (
    <div className="ds min-h-screen bg-background text-foreground p-6 space-y-6">
      <div>
        <h1 className="text-2xl font-semibold">Design system — prova visual</h1>
        <p className="text-sm text-muted-foreground">
          Rota de desenvolvimento apenas ({'`'}import.meta.env.DEV{'`'}). Não faz parte do app real.
        </p>
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Paleta</CardTitle>
        </CardHeader>
        <CardContent className="grid grid-cols-2 sm:grid-cols-4 gap-4">
          {SWATCHES.map(([name, cls]) => (
            <div key={name} className="space-y-2">
              <div className={`h-12 rounded-md ${cls}`} />
              <div className="text-xs text-muted-foreground">{name}</div>
            </div>
          ))}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Tipografia</CardTitle>
        </CardHeader>
        <CardContent className="space-y-2">
          {TYPE_SCALE.map(([cls, spec]) => (
            <div key={cls} className={cls}>
              {cls} — {spec} — O rato roeu a roupa do rei de Roma
            </div>
          ))}
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <KpiCard label="Documentos" value="20" caption="17 internos · 3 externos" trend="up" delta={12} />
        <KpiCard label="Aguardando assinatura" value="13" caption="Aguarda assinatura" trend="flat" />
        <KpiCard label="Riscos" value="2" caption="Risco declarado" trend="down" delta={-1} />
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Componentes</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="flex flex-wrap items-center gap-3">
            <Button>Primário</Button>
            <Button variant="secondary">Secundário</Button>
            <Button variant="outline">Outline</Button>
            <Button variant="ghost">Ghost</Button>
            <Button variant="destructive">Destrutivo</Button>
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <Badge>Default</Badge>
            <StatusBadge status="success" leftLabel="Assinado" />
            <StatusBadge status="warning" leftLabel="Em revisão" />
            <StatusBadge status="destructive" leftLabel="Vencido" />
            <StatusBadge status="info" leftLabel="Rascunho" rightLabel="v2" />
          </div>
          <Input placeholder="Buscar por título, parte ou metadados..." className="max-w-sm" />
          <div className="flex items-center gap-3">
            <Avatar>
              <AvatarFallback>GN</AvatarFallback>
            </Avatar>
            <Separator orientation="vertical" className="h-8" />
            <Skeleton className="h-8 w-32" />
          </div>
          <Tabs defaultValue="a">
            <TabsList>
              <TabsTrigger value="a">Aba A</TabsTrigger>
              <TabsTrigger value="b">Aba B</TabsTrigger>
            </TabsList>
            <TabsContent value="a">Conteúdo A</TabsContent>
            <TabsContent value="b">Conteúdo B</TabsContent>
          </Tabs>
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 lg:grid-cols-[240px_1fr] gap-4">
        <Card className="p-2">
          <SidebarNavGroup
            label="Central Jurídica"
            defaultOpen
            items={[
              { label: 'Dashboard', href: '#', active: true },
              { label: 'Documentos', href: '#' },
              { label: 'Partes', href: '#' },
            ]}
          />
        </Card>
        <Card>
          <CardContent className="pt-6">
            <DataTable<DocumentRow, unknown>
              columns={documentColumns}
              data={documentRows}
              searchColumnId="nome"
              searchPlaceholder="Buscar documento..."
            />
          </CardContent>
        </Card>
      </div>
    </div>
  );
};

export default DesignSystemPage;
