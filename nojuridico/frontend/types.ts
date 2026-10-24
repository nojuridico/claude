
export enum UserProfile {
  ADMIN = 'ADMIN',
  USER = 'USER',
  LAWYER = 'LAWYER'
}

export interface User {
  id: string;
  name: string;
  email: string;
  profile: UserProfile;
  active: boolean;
  specialties?: string[];
}

export enum PartyType {
  PF = 'PF',
  PJ = 'PJ'
}

export interface Party {
  id: string;
  type: PartyType;
  name: string;
  identifier: string;
  email: string;
  phone: string;
  // Endereço Detalhado
  zipCode?: string;
  address?: string; // Logradouro
  addressNumber?: string;
  complement?: string;
  neighborhood?: string;
  city?: string;
  state?: string;
  // Representante Legal (PJ)
  representativeName?: string;
  notes?: string;
  // Anexos
  cnpjCardBuffer?: string;
  cnpjCardName?: string;
  socialContractBuffer?: string;
  socialContractName?: string;
  idDocBuffer?: string;
  idDocName?: string;
}

export enum FieldType {
  TEXT = 'texto',
  NUMBER = 'número',
  CURRENCY = 'moeda',
  DATE = 'data',
  TEXTAREA = 'textarea'
}

export interface TemplateField {
  id: string;
  template_id: string;
  variableName: string;
  label: string;
  type: FieldType;
  required: boolean;
}

export interface Template {
  id: string;
  name: string;
  category: string;
  version: string;
  status: 'ativo' | 'inativo';
  fields: TemplateField[];
  contentTemplate: string;
  docxBuffer?: string;
  backgroundImage?: string;
  createdAt: string;
}

export type DocumentStatus = 
  | 'rascunho' 
  | 'em_revisao' 
  | 'enviado_assinatura' 
  | 'assinado' 
  | 'em_execucao' 
  | 'finalizado' 
  | 'rescindido';

export interface DocumentHistory {
  id: string;
  action: string;
  userName: string;
  timestamp: string;
}

export interface Document {
  id: string;
  templateId?: string;
  templateName?: string;
  title: string;
  status: DocumentStatus;
  content?: string;
  docxBuffer?: string;
  isExternal?: boolean;
  fileType?: 'pdf' | 'docx';
  parties: { partyId: string; role: string }[];
  values: Record<string, string>;
  folder?: string;
  createdAt: string;
  createdBy: string;
  
  // Metadados Estruturados
  contractValue?: number;
  adjustmentIndex?: string; // IPCA, IGP-M, etc
  termMonths?: number;
  operationType?: string; // Venda, Aluguel, Serviço
  
  // Gestão de Vínculos
  parentId?: string; // Para aditivos
  version: number;
  history: DocumentHistory[];
  
  expiryDate?: string;
  obligations?: string;
  warningActive?: boolean; // Risco Jurídico Declarado
  hasCriticalClause?: boolean; // Cláusula sensível / frágil
  criticalClauseNotes?: string; // Observações sobre a cláusula crítica
}

export interface Folder {
  id: string;
  name: string;
}

export type ComplianceStatus = 'valida' | 'a_vencer' | 'vencida' | 'pendente';
export type DependencyLevel = 'baixo' | 'médio' | 'alto';

export interface Certificate {
  id: string;
  partyId: string;
  name: string;
  category: string;
  issuer: string;
  issueDate?: string;
  expiryDate?: string;
  status: ComplianceStatus;
  mandatory: boolean;
  isActive: boolean;
  fileBuffer?: string;
  fileName?: string;
  updatedAt: string;
  observations?: string;
  hasDependency?: boolean;
  dependencyLevel?: DependencyLevel; // Nível de impacto da pendência
}

export enum ProxyStatus {
  ACTIVE = 'ativa',
  EXPIRING = 'a_vencer',
  EXPIRED = 'vencida',
  REVOKED = 'revogada',
  ARCHIVED = 'arquivada'
}

export enum ProxyRisk {
  LOW = 'baixo',
  MEDIUM = 'médio',
  HIGH = 'alto'
}

export interface Proxy {
  id: string;
  grantor: string;
  grantee: string;
  powers: string;
  issueDate: string;
  expiryDate?: string;
  status: ProxyStatus;
  risk: ProxyRisk;
  attachmentBuffer?: string;
  attachmentName?: string;
  createdAt: string;
}

export interface ChatMessage {
  id: string;
  role: 'user' | 'model';
  text: string;
  timestamp: Date;
}
