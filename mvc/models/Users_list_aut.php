<?php

/*
 * Liste des auteurs favoris
 */

class Users_list_aut extends Bdo_Db_Line

{



    public $table_name = 'users_list_aut';



    /**

     */

    public function __construct ($id = null)

    {

        if (is_array($id)) {

            $a_data = $id;

        }

        else {

            $a_data = array(

                    'USER_ID' => $id

            );

        }

        parent::__construct($this->table_name, $a_data);

    }

       public function select(){
           return " SELECT USER_ID, bd_auteur.ID_AUTEUR,
               bd_auteur.PSEUDO, bd_auteur.PRENOM, bd_auteur.NOM
               FROM users_list_aut inner join bd_auteur using(id_auteur)

            ";

       }

    public function majListAuteur($user_id, $listauteur)
    {
        /*
         * fonction pour mettre à jour la liste des auteurs favoris d'un user
         * En entrée :
         *  @user_id : identifiant du user
         *  @listauteur : tableau listant les identifiant d'auteur favoris pour ce user
         */
        $user_id = intval($user_id);
        if ($user_id <= 0) {
            return 0;
        }

        $ids = array_slice(
            array_values(
                array_unique(
                    array_filter(
                        array_map('intval', (array) $listauteur),
                        static fn($id) => $id > 0
                    )
                )
            ),
            0,
            20
        );

        $query = "DELETE FROM " . $this->table_name . " WHERE user_id = " . $user_id;
        Db_query($query);

        if (!empty($ids)) {
            $values = array();
            foreach ($ids as $idauteur) {
                $values[] = "(" . $user_id . ", " . $idauteur . ")";
            }
            $query = "INSERT INTO users_list_aut (USER_ID, ID_AUTEUR) VALUES " . implode(', ', $values);
            Db_query($query);
        }

        return count($ids);
    }

    public function getListForUser(int $userId): array
    {
        $userId = intval($userId);
        if ($userId <= 0) {
            return array();
        }

        $query = "SELECT bd_auteur.ID_AUTEUR, bd_auteur.PSEUDO, bd_auteur.PRENOM, bd_auteur.NOM
            FROM users_list_aut
            INNER JOIN bd_auteur ON bd_auteur.ID_AUTEUR = users_list_aut.ID_AUTEUR
            WHERE users_list_aut.USER_ID = " . $userId . "
            ORDER BY bd_auteur.PSEUDO ASC";
        $resultat = Db_query($query);

        return $resultat ? Db_fetch_all_obj($resultat) : array();
    }

    public function countForUser(int $userId): int
    {
        $userId = intval($userId);
        if ($userId <= 0) {
            return 0;
        }

        $query = "SELECT COUNT(*) AS NBR FROM " . $this->table_name . " WHERE USER_ID = " . $userId;
        $resultat = Db_query($query);
        if (!$resultat) {
            return 0;
        }
        $row = Db_fetch_object($resultat);
        Db_free_result($resultat);

        return $row ? intval($row->NBR) : 0;
    }


}
?>
