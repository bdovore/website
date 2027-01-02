<?php

class FicheAuteur {

    public function urlAuteur($o_auteur, $class = 'couvBig') {
      if (is_array($o_auteur)) {
        $o_auteur = (object) $o_auteur;
      }

      $id_link = $this->getURLAuteur($o_auteur);

      // couverture par defaut
      if (!$o_auteur->img_aut) $o_auteur->img_aut = "default_auteur.png";

      $x = getenv("HTTP_USER_AGENT");

      if (strpos($x, 'MSIE 7.0') || strpos($x, 'MSIE 6.0')) {
          return '#" onclick="window.open(' . "'" . $id_link . "','Serie','width=600,height=700,scrollbars=1')" . ';return false;';
      } else {
        // titre html
        $titleHtml = $o_auteur->pseudo;

        $html = '<a href="' . $id_link . '" title="' . $titleHtml . '">';

        switch ($class) {
          default: {
            $html .= '<img src="' . BDO_URL_IMAGE.'auteur/'. $o_auteur->img_aut .'" class="'. $class.'" title="'. $titleHtml.'"/></a>';
            break;
          }
        }
        return $html;
      }
    }

    public function getURLAuteur($o_auteur,$page=1) {
      if (is_array($o_auteur)) {
        $o_auteur = (object) $o_auteur;
      }
      return BDO_URL . 'macollection/messeries?auteur=' . $o_auteur->auteur . '&pseudo=' . $o_auteur->pseudo;
    }

    public function big($o_auteur,$sep=true) {
      if (is_array($o_auteur)) {
        $o_auteur = (object) $o_auteur;
      }

      $html = '<div class="cadre1 fiche_big">
                 <div style="float:left" class="mw50">';
      $html .= $this->urlAuteur($o_auteur);
      $html .= '</div>
                 <div class="mw50 couvleft">';

      // Nom de l'auteur (pseudo)
      $html .= '<h3>';
      $html .= '<a href="' . $this->getURLAuteur($o_auteur) . '" ';
      $html .= '   title="' . $o_auteur->pseudo . '">';
      $html .= htmlspecialchars($o_auteur->pseudo) . '</a></h3>';

      $html .= "<p class='fiche_album'>";
      
      // Nom = Nom[, prénom]|Pseudo
      if ($o_auteur->nom) $nom = $o_auteur->nom;
      if ($o_auteur->prenom) {
        if ($nom) $nom .= ", ";
        $nom .= $o_auteur->prenom;
      }
      // Pour systématiser le champ nom afin d'y mettre le lien vers la fiche Auteur,
      // En absence d'information, on y met le pseudo.
      if (!isset($nom)) $nom = $o_auteur->pseudo;
      $url =  BDO_URL . 'auteur-bd-' . $o_auteur->auteur . '-' .clean_url($o_auteur->pseudo);

      $html .= 'Nom : <a href="' .$url. '"><i>' . $nom . '</i></a><br>';

      // Activité
      $html .= "Activité : ";
      if ($o_auteur->scenar) $html .= '<span title="Scénariste" class="fas fa-file-signature"></span> ';
      if ($o_auteur->dessin) $html .= '<span title="Dessinateur" class="fas fa-pencil-alt"></span> ';
      if ($o_auteur->color) $html .= ' <span title="Coloriste" class="fas fa-palette"></span> ';
      $html .= '<br>';

      // Nombre d'albums
      $html .= "Albums dans la collection : ";
      $html .= '<a href="'.BDO_URL.'macollection/mesetageres?l_search=Auteur%3A'.  htmlspecialchars( $o_auteur->pseudo).'">' .$o_auteur->nbtomes."</a>";

      $html .= "</p>";
      $html .= '</div>';

      if ($sep) {
          $html .= '<hr class="expSep">';
      }
      $html .= '</div>';

      return $html;
    }

    public function card($o_auteur, $parabdEnabled = false) {
      if (is_array($o_auteur)) {
        $o_auteur = (object) $o_auteur;
      }

      $esc = function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      };

      $idAuteur = intval($o_auteur->auteur ?? 0);
      $pseudo = (string) ($o_auteur->pseudo ?? '');
      $imgAut = !empty($o_auteur->img_aut) ? (string) $o_auteur->img_aut : 'default_auteur.png';
      $imgSrc = BDO_URL_IMAGE . 'auteur/' . $imgAut;

      $slug = function_exists('clean_url')
        ? clean_url($pseudo)
        : trim(preg_replace('/[^a-z0-9]+/i', '-', strtolower($pseudo)), '-');
      $ficheUrl = BDO_URL . 'auteur-bd-' . $idAuteur . '-' . $slug;

      $civilParts = array();
      if (!empty($o_auteur->nom)) {
        $civilParts[] = trim((string) $o_auteur->nom);
      }
      if (!empty($o_auteur->prenom)) {
        $civilParts[] = trim((string) $o_auteur->prenom);
      }
      $civilName = implode(', ', $civilParts);

      $roles = array();
      if (!empty($o_auteur->scenar)) {
        $roles[] = array('label' => 'Scénariste', 'icon' => 'fas fa-file-signature', 'class' => 'collec-badge--wine');
      }
      if (!empty($o_auteur->dessin)) {
        $roles[] = array('label' => 'Dessinateur', 'icon' => 'fas fa-pencil-alt', 'class' => 'collec-badge--wine');
      }
      if (!empty($o_auteur->color)) {
        $roles[] = array('label' => 'Coloriste', 'icon' => 'fas fa-palette', 'class' => 'collec-badge--wine');
      }
      if ($parabdEnabled) {
        if (!empty($o_auteur->sculpt)) {
          $roles[] = array('label' => 'Sculpteur', 'icon' => 'fas fa-cubes', 'class' => '');
        }
        if (!empty($o_auteur->design)) {
          $roles[] = array('label' => 'Designer', 'icon' => 'fas fa-drafting-compass', 'class' => '');
        }
        if (!empty($o_auteur->paint)) {
          $roles[] = array('label' => 'Peintre', 'icon' => 'fas fa-paint-brush', 'class' => '');
        }
        if (!empty($o_auteur->artist)) {
          $roles[] = array('label' => 'Artiste', 'icon' => 'fas fa-star', 'class' => '');
        }
      }

      $nbtomes = intval($o_auteur->nbtomes ?? 0);
      $nbparabd = intval($o_auteur->nbparabd ?? 0);

      $html = '<article class="auteur-card">';
      $html .= '<a class="auteur-card-media" href="' . $esc($ficheUrl) . '" title="' . $esc('Fiche de ' . $pseudo) . '">';
      $html .= '<img class="auteur-card-img" src="' . $esc($imgSrc) . '" alt="' . $esc('Portrait de ' . $pseudo) . '" loading="lazy" />';
      $html .= '</a>';

      $html .= '<div class="auteur-card-body">';
      $html .= '<div class="auteur-card-identity">';
      $html .= '<h2 class="auteur-card-pseudo"><a href="' . $esc($ficheUrl) . '">' . $esc($pseudo) . '</a></h2>';
      if ($civilName !== '' && $civilName !== $pseudo) {
        $html .= '<p class="auteur-card-civil"><a href="' . $esc($ficheUrl) . '">' . $esc($civilName) . '</a></p>';
      }
      $html .= '</div>';

      if (!empty($roles)) {
        $html .= '<div class="collec-badges auteur-card-roles">';
        foreach ($roles as $role) {
          $badgeClass = 'collec-badge' . ($role['class'] !== '' ? ' ' . $role['class'] : '');
          $html .= '<span class="' . $esc($badgeClass) . '"><i class="' . $esc($role['icon']) . '" aria-hidden="true"></i> ' . $esc($role['label']) . '</span>';
        }
        $html .= '</div>';
      }

      if ($nbtomes > 0 || ($parabdEnabled && $nbparabd > 0)) {
        $html .= '<div class="auteur-card-stats">';
        if ($nbtomes > 0) {
          $albumsUrl = BDO_URL . 'macollection/mesetageres?l_search=' . urlencode('Auteur:' . $pseudo);
          $seriesUrl = BDO_URL . 'macollection/messeries?auteur=' . $idAuteur . '&pseudo=' . urlencode($pseudo);
          $albumLabel = $nbtomes . ' ' . ($nbtomes > 1 ? 'albums' : 'album');
          $html .= '<a class="auteur-stat-link" href="' . $esc($albumsUrl) . '">';
          $html .= '<i class="fas fa-book" aria-hidden="true"></i> <span>' . $esc($albumLabel) . '</span>';
          $html .= '</a>';
          $html .= '<a class="auteur-stat-link" href="' . $esc($seriesUrl) . '">';
          $html .= '<i class="fas fa-layer-group" aria-hidden="true"></i> <span>Voir ses séries</span>';
          $html .= '</a>';
        }
        if ($parabdEnabled && $nbparabd > 0) {
          $parabdUrl = BDO_URL . 'macollection/parabd?q=' . urlencode($pseudo);
          $parabdLabel = $nbparabd . ' ' . ($nbparabd > 1 ? 'objets Para-BD' : 'objet Para-BD');
          $html .= '<a class="auteur-stat-link auteur-stat-link--parabd" href="' . $esc($parabdUrl) . '">';
          $html .= '<i class="fas fa-gem" aria-hidden="true"></i> <span>' . $esc($parabdLabel) . '</span>';
          $html .= '</a>';
        }
        $html .= '</div>';
      }

      $html .= '</div>';
      $html .= '</article>';

      return $html;
    }
}
