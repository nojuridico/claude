
import { User, UserProfile, Party, Template, Document, Folder, Certificate, PartyType, FieldType, ComplianceStatus } from '../types';

export const mockUser: User = {
  id: 'admin',
  name: 'Dr. Usuário Gestor',
  email: 'contato@nojuridico.com.br',
  profile: UserProfile.ADMIN,
  active: true
};

export const mockParties: Party[] = [
  {
    id: 'mock-party-1',
    type: PartyType.PJ,
    name: 'CASA8 DESENVOLVIMENTO DE SOFTWARE LTDA',
    identifier: '12.345.678/0001-90',
    email: 'juridico@casa8.io',
    phone: '(11) 99999-8888',
    zipCode: '01310-100',
    address: 'Avenida Paulista',
    addressNumber: '1000',
    neighborhood: 'Bela Vista',
    city: 'São Paulo',
    state: 'SP',
    representativeName: 'Arthur Silva',
    notes: 'Cliente premium de tecnologia.'
  }
];

export const mockTemplates: Template[] = [
  {
    id: 'mock-template-1',
    name: 'Contrato de Prestação de Serviços de TI',
    category: 'Serviços',
    version: '1.2',
    status: 'ativo',
    fields: [
      { id: 'f1', template_id: 'mock-template-1', variableName: 'objeto_detalhado', label: 'Objeto Detalhado', type: FieldType.TEXTAREA, required: true },
      { id: 'f2', template_id: 'mock-template-1', variableName: 'prazo_entrega', label: 'Prazo de Entrega', type: FieldType.DATE, required: true }
    ],
    contentTemplate: `
      <h2 style="text-align: center;">CONTRATO DE PRESTAÇÃO DE SERVIÇOS DE TECNOLOGIA</h2>
      <p>Pelo presente instrumento, a <strong>{{contratante_nome}}</strong> contrata a <strong>{{contratado_nome}}</strong> para a execução do seguinte objeto: {{objeto_detalhado}}.</p>
      <p>O valor total acordado é de {{valor_contrato}}, com reajuste anual pelo índice {{indice_reajuste}}.</p>
      <p>O prazo para entrega final é {{prazo_entrega}}.</p>
    `,
    createdAt: '01/01/2024'
  }
];

export const mockDocuments: Document[] = [
  {
    id: 'mock-doc-1',
    templateId: 'mock-template-1',
    templateName: 'Contrato de Prestação de Serviços de TI',
    title: 'Projeto App Mobile - Alpha Corp',
    status: 'em_execucao',
    contractValue: 45000,
    operationType: 'Serviço',
    termMonths: 6,
    adjustmentIndex: 'IPCA',
    version: 1,
    history: [
      { id: 'h1', action: 'Documento Gerado via Wizard', userName: 'Dr. Usuário Gestor', timestamp: '10/02/2024 14:30' },
      { id: 'h2', action: 'Assinaturas Coletadas', userName: 'Sistema', timestamp: '12/02/2024 09:15' }
    ],
    parties: [
      { partyId: 'mock-party-1', role: 'Contratado' }
    ],
    values: {
      objeto_detalhado: 'Desenvolvimento de aplicativo iOS e Android para gestão de estoque.',
      prazo_entrega: '2024-08-15'
    },
    createdAt: '10/02/2024',
    createdBy: 'Dr. Usuário Gestor',
    expiryDate: '10/08/2024',
    hasCriticalClause: false,
    warningActive: false
  },
  {
    id: 'mock-doc-2',
    templateId: 'mock-template-1',
    templateName: 'Contrato de Parceria de Negócios',
    title: 'Acordo de Joint Venture - Beta Solutions',
    status: 'em_execucao',
    contractValue: 120000,
    operationType: 'Parceria',
    termMonths: 24,
    adjustmentIndex: 'IGP-M',
    version: 1,
    history: [
      { id: 'h3', action: 'Documento Gerado', userName: 'Dr. Usuário Gestor', timestamp: '05/03/2024 10:00' },
    ],
    parties: [
      { partyId: 'mock-party-1', role: 'Parceira Principal' }
    ],
    values: {},
    createdAt: '05/03/2024',
    createdBy: 'Dr. Usuário Gestor',
    expiryDate: '05/03/2026',
    hasCriticalClause: true,
    criticalClauseNotes: 'Cláusula de exclusividade com redação ambígua, potencial risco de litígio.',
    warningActive: false
  },
  {
    id: 'mock-doc-3',
    templateId: 'mock-template-1',
    templateName: 'Termo de Confidencialidade',
    title: 'NDA - Projeto Secreto Gama',
    status: 'rascunho',
    contractValue: 0,
    operationType: 'Confidencialidade',
    version: 1,
    history: [
      { id: 'h4', action: 'Documento Criado', userName: 'Dr. Usuário Gestor', timestamp: '15/04/2024 11:30' },
    ],
    parties: [
      { partyId: 'mock-party-1', role: 'Divulgador' }
    ],
    values: {},
    createdAt: '15/04/2024',
    createdBy: 'Dr. Usuário Gestor',
    expiryDate: undefined,
    hasCriticalClause: false,
    warningActive: true,
    criticalClauseNotes: 'Risco declarado: Pendência de aprovação final do conselho antes da execução.'
  }
];

export const mockCertificates: Certificate[] = [
  {
    id: 'mock-cert-1',
    partyId: 'mock-party-1',
    name: 'CND Federal (Receita/PGFN)',
    category: 'Fiscal Federal',
    issuer: 'Receita Federal',
    issueDate: '01/01/2024',
    expiryDate: '01/07/2024',
    status: 'valida',
    mandatory: true,
    isActive: true,
    updatedAt: '01/01/2024',
    observations: 'Certidão negativa sem ressalvas.',
    hasDependency: false
  },
  {
    id: 'mock-cert-2',
    partyId: 'mock-party-1',
    name: 'Certidão de Débitos Mobiliários (ISS)',
    category: 'Fiscal Municipal',
    issuer: 'Prefeitura de São Paulo',
    issueDate: '10/10/2023',
    expiryDate: '10/04/2024',
    status: 'vencida',
    mandatory: true,
    isActive: true,
    updatedAt: '10/10/2023',
    observations: 'Vencida há mais de 30 dias. Necessário regularizar parcelamento.',
    hasDependency: true,
    dependencyLevel: 'alto'
  },
  {
    id: 'mock-cert-3',
    partyId: 'mock-party-1',
    name: 'FGTS - Certificado de Regularidade',
    category: 'Fiscal Federal',
    issuer: 'Caixa Econômica',
    issueDate: '15/02/2024',
    expiryDate: new Date(new Date().getTime() + (3 * 24 * 60 * 60 * 1000)).toLocaleDateString('pt-BR'), // Vence em 3 dias
    status: 'a_vencer',
    mandatory: true,
    isActive: true,
    updatedAt: '15/02/2024',
    observations: 'Vencimento iminente. Sistema de alerta ativado.',
    hasDependency: false
  },
  {
    id: 'mock-cert-4',
    partyId: 'mock-party-1',
    name: 'Certidão Negativa de Débitos Trabalhistas (CNDT)',
    category: 'Trabalhista',
    issuer: 'TST',
    issueDate: '01/03/2024',
    expiryDate: '01/09/2024',
    status: 'valida',
    mandatory: true,
    isActive: true,
    updatedAt: '01/03/2024',
    observations: 'Pendência de atualização de dados cadastrais no MTE.',
    hasDependency: true,
    dependencyLevel: 'médio'
  }
];

export const mockFolders: Folder[] = [
  { id: 'folder-tech', name: 'Tecnologia' },
  { id: 'folder-rh', name: 'Recursos Humanos' }
];
