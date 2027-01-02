<?php

namespace App\Enums;

enum BlockType: string
{
  case SoldOut = 'sold_out';
  case Partial = 'partial';

  /** I vecchi blocchi, compresa «Chiusura», conservano il numero di posti inserito. */
  case Maintenance = 'maintenance';
  case Closure = 'closure';
  case Internal = 'internal';
  case Other = 'other';

  public function label(): string
  {
    return match ($this) {
      BlockType::SoldOut => 'Parcheggio esaurito',
      BlockType::Partial => 'Blocco parziale',
      BlockType::Maintenance => 'Manutenzione',
      BlockType::Closure => 'Chiusura',
      BlockType::Internal => 'Interno',
      BlockType::Other => 'Altro',
    };
  }
}
